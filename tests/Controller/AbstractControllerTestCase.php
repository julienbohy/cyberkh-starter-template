<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Factory\UserFactory;
use App\Tests\RealTime\HubSpy;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * The pages are asserted through their translation keys, not their texts.
 */
abstract class AbstractControllerTestCase extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // The recorded updates are static: they would leak from one test into the next.
        HubSpy::reset();
    }

    /**
     * @param array<string, string> $parameters
     */
    protected function trans(string $id, array $parameters = [], string $domain = 'messages', string $locale = 'en'): string
    {
        // Explicit: a request switches the locale of the translator, and it stays switched after it.
        return static::getContainer()->get(TranslatorInterface::class)->trans($id, $parameters, $domain, $locale);
    }

    protected function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm($this->trans('login.submit'), [
            '_username' => $email,
            '_password' => $password,
        ]);
    }

    /**
     * Logs a super admin in through the login form: /admin requires a recent interactive login,
     * which loginUser() does not record.
     */
    protected function logInAsSuperAdmin(): User
    {
        $superAdmin = UserFactory::new()->superAdmin()->create();
        $this->logIn($superAdmin->getEmail(), UserFactory::DEFAULT_PASSWORD);

        return $superAdmin;
    }

    /**
     * Submits the logout form of the user menu, as the logout only accepts a POST.
     */
    protected function logOut(): void
    {
        $this->client->request('GET', '/');
        $this->client->submitForm($this->trans('nav.logout'));
    }

    /**
     * The only email sent, so far, by the current test.
     */
    protected function sentEmail(): Email
    {
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    /**
     * The first link of the email whose URL contains $path.
     */
    protected function linkOf(Email $email, string $path): string
    {
        self::assertSame(1, preg_match('#href="(http://localhost' . preg_quote($path, '#') . '[^"]*)"#', (string) $email->getHtmlBody(), $matches));

        return html_entity_decode($matches[1]);
    }

    /**
     * The topics the Mercure subscriber cookie of the last response grants, flattened from its
     * protocol 1.0 "authorization_details"; [] without a cookie. Decoded, not verified: the hub
     * checks the signature, the tests check what the page asked it to grant.
     *
     * @return list<string>
     */
    protected function mercureGrantedTopics(): array
    {
        $jwt = null;
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === '__Secure-mercure_access_token') {
                $jwt = $cookie->getValue();
            }
        }

        if ($jwt === null) {
            return [];
        }

        $segments = explode('.', $jwt);
        self::assertCount(3, $segments);
        $json = base64_decode(strtr($segments[1], '-_', '+/'), true);
        self::assertIsString($json);
        $payload = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $details = $payload['authorization_details'] ?? [];
        self::assertIsArray($details);

        $topics = [];
        foreach ($details as $detail) {
            self::assertIsArray($detail);
            $actions = $detail['actions'] ?? [];
            $matchers = $detail['topics'] ?? [];
            self::assertIsArray($actions);
            self::assertIsArray($matchers);
            if (! \in_array('subscribe', $actions, true)) {
                continue;
            }

            foreach ($matchers as $matcher) {
                self::assertIsArray($matcher);
                self::assertIsString($matcher['match'] ?? null);
                $topics[] = $matcher['match'];
            }
        }

        return $topics;
    }

    /**
     * The `match` parameters of the stream source of the last page: what it subscribes to, as opposed
     * to what the cookie grants.
     *
     * @return list<string>
     */
    protected function subscribedTopics(): array
    {
        $src = (string) $this->client->getCrawler()->filter('turbo-mercure-stream-source[private]')->attr('src');
        $query = (string) parse_url($src, \PHP_URL_QUERY);
        $topics = [];
        foreach (explode('&', $query) as $pair) {
            if (str_starts_with($pair, 'match=')) {
                $topics[] = rawurldecode(substr($pair, \strlen('match=')));
            }
        }

        return $topics;
    }

    /**
     * Exactly one update was published since the start of the test: a private Turbo `refresh` on the topic.
     */
    protected function assertOneLiveRefresh(string $topic): void
    {
        $updates = HubSpy::updates();
        self::assertCount(1, $updates);
        self::assertSame([$topic], $updates[0]->getTopics());
        self::assertTrue($updates[0]->isPrivate());
        self::assertStringContainsString('action="refresh"', $updates[0]->getData());
    }
}

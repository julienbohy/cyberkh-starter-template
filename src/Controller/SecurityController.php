<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route(path: '/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // A signed-in user comes here only when a page asks for a recent login (IS_AUTHENTICATED_RECENTLY).
        $reAuthenticating = $authenticationUtils->getReAuthenticationAttribute() !== null;
        if ($this->getUser() !== null && ! $reAuthenticating) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
            're_authenticating' => $reAuthenticating,
        ]);
    }

    /**
     * POST only: a link or an image elsewhere cannot log a user out.
     */
    #[Route(path: '/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): void
    {
        throw new \LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');
    }

    /**
     * The firewall switches the user here (switch_user.path), with a CSRF token. POST only, so that a
     * link cannot switch the user of a super admin.
     */
    #[Route(path: '/switch-user', name: 'app_switch_user', methods: ['POST'])]
    public function switchUser(): void
    {
        throw new \LogicException('Intercepted by the switch_user listener of the firewall.');
    }
}

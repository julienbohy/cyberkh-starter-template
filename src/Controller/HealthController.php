<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The probes of Kubernetes: the application answers. Out of the firewalls and stateless, it
 * reads neither the database nor the session, so that a down database does not restart the pods.
 */
final class HealthController extends AbstractController
{
    #[Route(path: '/healthz', name: 'app_health', methods: ['GET', 'HEAD'], stateless: true)]
    public function __invoke(): Response
    {
        return new Response('ok', Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'no-store',
        ]);
    }
}

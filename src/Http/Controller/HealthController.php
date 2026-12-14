<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Application;
use Croon\Http\Controller;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Liveness probe used by the installer, the updater, and monitoring; it
 * answers in maintenance mode too, and says so.
 */
final readonly class HealthController implements Controller
{
    public function __construct(private bool $maintenance = false) {}

    public function __invoke(Request $request): Response
    {
        return new JsonResponse([
            'status' => 'ok',
            'version' => Application::VERSION,
            'maintenance' => $this->maintenance,
        ]);
    }
}

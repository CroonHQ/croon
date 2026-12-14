<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Http\Controller;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Croon is headless: its root URL leads to the installer until the
 * installation is done, and to the admin panel afterwards.
 */
final readonly class RootController implements Controller
{
    public function __construct(private bool $installed) {}

    public function __invoke(Request $request): Response
    {
        return new RedirectResponse($request->getBasePath() . ($this->installed ? '/admin/' : '/install/'));
    }
}

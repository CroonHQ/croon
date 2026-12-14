<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Http\Controller;
use Croon\Http\ProblemResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a compiled single-page app (the admin panel or the installer) for
 * every URL under its prefix, so the app owns client-side routing.
 *
 * The injected `<base>` element makes the app's relative asset URLs work
 * whatever folder Croon is installed in, and the `croon-base` meta tag
 * gives the app the installation URL; a `croon-modules` meta tag lists the
 * panel code of the packages loaded, which the panel imports as it starts.
 * When the app is not available in the current state (the panel before installing, the installer after), the
 * visitor is sent to `$redirectPath`.
 *
 * The apps load everything from this installation and run no inline
 * script, so their content security policy allows nothing else: a script
 * injected into the page does not run, and the page cannot be framed by
 * another site. Inline styles stay allowed because the apps' libraries set
 * them, and a style cannot run code.
 */
final readonly class ShellController implements Controller
{
    private const string HEAD = '<head>';

    private const string POLICY = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob:; media-src 'self' blob:; font-src 'self' data:; connect-src 'self'; "
        . "object-src 'none'; base-uri 'self'; frame-ancestors 'none'";

    /**
     * @param  list<string>  $modules  panel code to import, by its address from the installation's folder
     */
    public function __construct(
        private string $indexFile,
        private bool $available,
        private string $redirectPath,
        private array $modules = [],
    ) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->available) {
            return new RedirectResponse($request->getBasePath() . $this->redirectPath);
        }

        $html = is_file($this->indexFile) ? file_get_contents($this->indexFile) : false;

        if ($html === false || substr_count($html, self::HEAD) !== 1) {
            return ProblemResponse::create(
                Response::HTTP_SERVICE_UNAVAILABLE,
                'The Croon interface has not been built.',
            );
        }

        $basePath = htmlspecialchars($request->getBasePath());
        $head = self::HEAD . sprintf(
            '<base href="%1$s/assets/panel/"><meta name="croon-base" content="%1$s">',
            $basePath,
        ) . ($this->modules === [] ? '' : sprintf(
            '<meta name="croon-modules" content="%s">',
            implode(' ', array_map(static fn(string $path): string => "{$basePath}/" . htmlspecialchars($path), $this->modules)),
        ));

        return new Response(str_replace(self::HEAD, $head, $html), Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-cache, private',
            'Content-Security-Policy' => self::POLICY,
            'X-Frame-Options' => 'DENY',
        ]);
    }
}

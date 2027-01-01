<?php

declare(strict_types=1);

namespace Croon;

use Croon\Http\ContentAccess;
use Croon\Http\ControllerResolver;
use Croon\Http\HttpsRedirect;
use Croon\Http\Kernel;
use Croon\Http\ProblemResponse;
use Croon\Http\Routes;
use Croon\Log\ErrorLogLogger;
use Croon\Support\LongRequest;
use Croon\Update\Maintenance;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Entry point of a Croon installation: wires the HTTP kernel for the
 * folder Croon is installed in. Tests may pass a prepared container.
 * While an update or a restore runs, it answers what maintenance mode holds
 * back before any route or service is touched.
 */
final readonly class Application
{
    public const string VERSION = '1.4.0';

    private Kernel $kernel;

    private Container $container;

    public function __construct(string|Container $installation)
    {
        $this->container = $installation instanceof Container ? $installation : new Container(new Paths($installation));
        $this->kernel = new Kernel(Routes::create(), new ControllerResolver($this->container), new ErrorLogLogger(), new HttpsRedirect($this->container));
    }

    public function handle(Request $request): Response
    {
        self::writeShortestFloats();

        $maintenance = $this->maintenance();

        if ($maintenance !== null && Maintenance::holds($request->getPathInfo(), $maintenance)) {
            $response = ProblemResponse::create(Response::HTTP_SERVICE_UNAVAILABLE, Maintenance::detail($maintenance), ['reason' => 'maintenance']);
            $response->headers->set('Retry-After', (string) Maintenance::RETRY_AFTER);

            // A site that reads content from the browser must be able to read why it got none.
            if (Routes::servesSites($request->getPathInfo())) {
                $response->headers->add(ContentAccess::CORS);
            }

            return Kernel::secure($response)->prepare($request);
        }

        return $this->closeBeforeMail($this->kernel->handle($request));
    }

    /**
     * Runs after the response was sent (`index.php`): checks for scheduled
     * publications that are due (at most once a minute), makes a few of the
     * images' placeholders still to be made, then delivers webhooks. Where
     * PHP-FPM or LiteSpeed already finished the response, the client no
     * longer waits for this, so any request that used the database does it;
     * elsewhere it adds to the request's time, so only admin API requests,
     * the calls of agents (MCP), the scheduler's address, and deploys'
     * report addresses, which no site waits on, do it, never a site's
     * Content API reads. A failure is logged and never reaches anyone.
     */
    public function terminate(Request $request): void
    {
        $path = $request->getPathInfo();

        try {
            $this->container->afterResponse(
                self::detached(),
                str_starts_with($path, '/api/admin/') || $path === '/api/mcp' || str_starts_with($path, '/api/scheduler/') || str_starts_with($path, '/api/deploys/'),
            );
        } catch (Throwable $exception) {
            (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);
        }
    }

    /**
     * Has every answer write a float in its shortest exact form, 0.5256,
     * as PHP does unless the host sets `serialize_precision` to digits,
     * which writes the same number as 0.52559999999999996. A host that
     * disables `ini_set` keeps its own form: longer, but the same number.
     */
    private static function writeShortestFloats(): void
    {
        if (function_exists('ini_set')) {
            ini_set('serialize_precision', '-1');
        }
    }

    /**
     * Why maintenance mode is on, if it is, once a restore that a request
     * left halfway is undone or finished: until then neither the files nor
     * the sessions can be told.
     */
    private function maintenance(): ?string
    {
        $maintenance = $this->container->maintenance();
        $reason = $maintenance->reason($this->container->clock->now());

        // While a request is at it, not even the database is opened.
        if ($reason !== Maintenance::RESTORE || $this->container->isRestoreExchanging()) {
            return $reason;
        }

        try {
            $this->container->backupRestorer()->recover();
        } catch (Throwable $exception) {
            // Nothing is served meanwhile; the next request tries again.
            (new ErrorLogLogger())->error('A restore that stopped halfway could not be settled: ' . $exception->getMessage(), ['exception' => $exception]);
        }

        return $maintenance->reason($this->container->clock->now());
    }

    /**
     * Where the server cannot finish the response before `terminate()`
     * (mod_php, CGI), a response that queued emails is sent whole and
     * closes the connection: with its length known and nothing compressing
     * it, the client has its answer before the mail server is reached, so
     * how long a password reset request takes says nothing about whether
     * an email went out. PHP keeps running after the client leaves.
     */
    private function closeBeforeMail(Response $response): Response
    {
        if (self::detached() || ! $this->container->queuedMail()) {
            return $response;
        }

        LongRequest::outliveClient();
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
        $response->headers->set('Connection', 'close');
        $response->headers->addCacheControlDirective('no-transform');

        return $response;
    }

    /**
     * Whether PHP-FPM or LiteSpeed finishes the response for the client
     * before `terminate()` runs.
     */
    private static function detached(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }
}

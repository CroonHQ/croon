<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\ControllerResolver;
use Croon\Http\Kernel;
use Croon\Paths;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class FailingController implements Controller
{
    public function __invoke(Request $request): Response
    {
        throw new RuntimeException('Boom');
    }
}

final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $entries = [];

    /**
     * @param  array<string, mixed>  $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}

function kernelWith(string $path, mixed $controller, MemoryLogger $logger = new MemoryLogger()): Kernel
{
    $routes = new RouteCollection();
    $routes->add('test', new Route($path, [Kernel::CONTROLLER => $controller]));

    return new Kernel($routes, new ControllerResolver(new Container(new Paths(sys_get_temp_dir()))), $logger);
}

it('logs a controller exception and answers with a problem response that hides it', function (): void {
    $logger = new MemoryLogger();
    $response = kernelWith('/fail', FailingController::class, $logger)->handle(Request::create('/fail'));

    expect($response->getStatusCode())->toBe(500)
        ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and($response->getContent())->not->toContain('Boom')
        ->and($logger->entries)->toHaveCount(1)
        ->and($logger->entries[0]['context']['exception'] ?? null)->toBeInstanceOf(RuntimeException::class);
});

it('fails safely when a route names no valid controller', function (mixed $controller): void {
    $response = kernelWith('/broken', $controller)->handle(Request::create('/broken'));

    expect($response->getStatusCode())->toBe(500);
})->with([null, stdClass::class]);

<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Content\Scheduling\SchedulerKey;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The scheduler's address, `/api/scheduler/{key}`, for a host's cron or an
 * uptime monitor (GET or POST): it carries out the schedules that are due
 * now, without waiting for the next request, and answers what it did
 * (`ran: false` while another request runs it). Without the right key it
 * answers 404, as an address that does not exist.
 */
final readonly class SchedulerController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        $key = $request->attributes->get('key');

        if (! $this->container->installed() || ! is_string($key) || ! SchedulerKey::matches($this->container->config()->secret, $key)) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $report = $this->container->scheduleTrigger()->now();
        $response = new JsonResponse($report === null ? ['ran' => false] : ['ran' => true, ...$report->toArray()]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Deploys\BuildReport;
use Croon\Deploys\DeployReportKey;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A deploy's report address, `/api/deploys/{id}/reports/{key}`, which the
 * site's build calls (POST) to say it `started`, `succeeded`, or `failed`,
 * with an optional `reason`: as JSON, as form fields (`curl -d`), or in
 * the query string. It records the build on the deploy and answers how it
 * stands. Without the right key, or for a deploy that does not exist, it
 * answers 404, as an address that does not exist.
 */
final readonly class DeployReportController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        $id = $request->attributes->get('id');
        $key = $request->attributes->get('key');

        if (! $this->container->installed() || ! is_string($id) || ! is_string($key) || ! DeployReportKey::matches($this->container->config()->secret, $id, $key)) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $deploy = $this->container->deploys()->find($id) ?? throw new HttpError(Response::HTTP_NOT_FOUND);
        $input = self::input($request);
        $status = $input['status'] ?? null;
        $reason = $input['reason'] ?? null;
        $report = is_string($status) ? BuildReport::tryFrom($status) : null;
        $errors = [];

        if ($report === null) {
            $errors['status'] = $status === null ? 'required' : 'invalid';
        }

        // Kept and sent back as JSON: text that is not UTF-8 could never be encoded.
        if ($reason !== null && (! is_string($reason) || ! mb_check_encoding($reason, 'UTF-8'))) {
            $errors['reason'] = 'invalid';
        }

        if ($report === null || $errors !== []) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Send status: started, succeeded, or failed, and optionally a reason.', ['errors' => $errors]);
        }

        $build = $this->container->buildReports()->record($deploy, $report, is_string($reason) ? $reason : null);
        $response = new JsonResponse(['build' => [
            'id' => $build->id,
            'status' => $build->status->value,
            'source' => $build->source->value,
            'reason' => $build->reason,
        ]]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The report's fields, from a JSON body, form fields, or the query
     * string, in that order.
     *
     * @return array<mixed>
     */
    private static function input(Request $request): array
    {
        if ($request->getContentTypeFormat() === 'json') {
            return JsonBody::decode($request);
        }

        return $request->request->all() + $request->query->all();
    }
}

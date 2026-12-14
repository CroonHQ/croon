<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Install\InstallPackages;
use Croon\Install\InstallPasswordThrottle;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/install/packages`: the packages in `storage/packages/`, with
 * what they hold for those the `password` they were made with opens; anyone
 * else learns only how many there are, from `GET /api/install`. A password
 * that opens none of them is wrong, and wrong ones are throttled by address.
 */
final readonly class InstallPackagesController implements Controller
{
    public function __construct(
        private bool $installed,
        private InstallPackages $packages,
        private InstallPasswordThrottle $throttle,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($this->installed) {
            throw new HttpError(Response::HTTP_CONFLICT, 'Croon is already installed.');
        }

        $address = $request->getClientIp() ?? '';
        $now = new DateTimeImmutable();
        $retryAfter = $this->throttle->retryAfter($address, $now);

        if ($retryAfter > 0) {
            throw new HttpError(Response::HTTP_TOO_MANY_REQUESTS, 'Too many wrong package passwords. Try again later.', ['retryAfter' => $retryAfter]);
        }

        $password = JsonBody::decode($request)['password'] ?? null;

        if (! is_string($password) || $password === '') {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'The package password is required.', ['errors' => ['packagePassword' => 'required']]);
        }

        if (strlen($password) > 1024) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'The package password is not correct.', ['errors' => ['packagePassword' => 'invalid']]);
        }

        $packages = $this->packages->unlocked($password);

        if ($packages === null) {
            $this->throttle->recordFailure($address, $now);

            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'The package password is not correct.', ['errors' => ['packagePassword' => 'invalid']]);
        }

        $this->throttle->clear($address);

        return new JsonResponse(['packages' => $packages], headers: ['Cache-Control' => 'no-store']);
    }
}

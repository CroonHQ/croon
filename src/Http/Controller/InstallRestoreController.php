<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Actor;
use Croon\Auth\Authenticator;
use Croon\Auth\LoginThrottle;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Croon\Install\InstallationInProgress;
use Croon\Install\InstallPackages;
use Croon\Install\InstallPasswordThrottle;
use Croon\Install\PackageRestore;
use Croon\Jobs\Job;
use Croon\Operations\OperationConflict;
use Croon\Users\User;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/api/install/restore`: the installer page drives an installation from
 * a package through it (see `PackageRestore`). `GET` answers the restore
 * and the packages to choose from; `POST .../run` runs one batch,
 * `.../confirm` confirms the verified package with its `password` (none
 * to leave people and secrets out), `.../cancel` cancels a restore waiting
 * for that or stopped by an error, `.../start` restores another `file`
 * after one failed for good, with its `password` (wrong ones throttled by
 * address, as in the installer), and `.../finish` ends the installation
 * without a package. Only the administrator the installer created may, with
 * the session the installer opened for them or one from `.../sign-in`
 * (`email`, `password`, throttled as signing in to the panel is), so the
 * page resumes after a reload or in another browser.
 */
final readonly class InstallRestoreController implements Controller
{
    public function __construct(
        private bool $installed,
        private PackageRestore $restore,
        private InstallPackages $packages,
        private InstallPasswordThrottle $throttle,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($this->installed) {
            throw new HttpError(Response::HTTP_CONFLICT, 'Croon is already installed.', ['reason' => 'installed']);
        }

        if (! $this->restore->isPending()) {
            throw new HttpError(Response::HTTP_CONFLICT, 'No package is being restored.', ['reason' => 'not_restoring']);
        }

        $action = $request->attributes->getString('action', 'status');

        if ($request->isMethod('POST')) {
            SameOrigin::verify($request);
        }

        try {
            if ($action === 'sign-in') {
                return $this->signIn($request);
            }

            $user = $this->administrator($request);
            $body = $request->isMethod('POST') ? JsonBody::decode($request) : [];
            $password = is_string($body['password'] ?? null) && $body['password'] !== '' ? $body['password'] : null;
            $actor = $this->restore->services()->authenticator()->person($user);

            return match ($action) {
                'run' => $this->answer($request, $this->restore->run()),
                'confirm' => $this->answer($request, $this->restore->confirm($password, $actor)),
                'cancel' => $this->answer($request, $this->restore->cancel(), $this->packages->all()),
                'start' => $this->answer($request, $this->start($request, is_string($body['file'] ?? null) ? $body['file'] : '', $password, $actor)),
                'finish' => $this->finished($request),
                default => $this->answer($request, $this->restore->job(), $this->packages->all()),
            };
        } catch (OperationConflict $exception) {
            throw new HttpError(Response::HTTP_CONFLICT, 'The restore cannot do this now.', ['reason' => $exception->reason, ...$exception->details]);
        } catch (ValidationFailed $exception) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Some fields are invalid.', ['errors' => $exception->errors]);
        } catch (InstallationInProgress) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Another request is restoring this installation. Try again.');
        }
    }

    /**
     * Starts restoring `$file` with its password, throttling wrong ones.
     *
     * @throws HttpError 429 while the address must wait
     * @throws OperationConflict
     * @throws ValidationFailed
     * @throws InstallationInProgress
     */
    private function start(Request $request, string $file, #[SensitiveParameter] ?string $password, Actor $actor): Job
    {
        $address = $request->getClientIp() ?? '';
        $now = new DateTimeImmutable();
        $retryAfter = $this->throttle->retryAfter($address, $now);

        if ($retryAfter > 0) {
            throw new HttpError(Response::HTTP_TOO_MANY_REQUESTS, 'Too many wrong package passwords. Try again later.', ['retryAfter' => $retryAfter, 'errors' => ['packagePassword' => 'throttled']]);
        }

        try {
            $job = $this->restore->start($file, $password, $actor);
        } catch (ValidationFailed $exception) {
            if (($exception->errors['packagePassword'] ?? null) === 'invalid') {
                $this->throttle->recordFailure($address, $now);
            }

            throw $exception;
        }

        $this->throttle->clear($address);

        return $job;
    }

    /**
     * @throws HttpError 401 without the session of the administrator who restores
     * @throws OperationConflict
     */
    private function administrator(Request $request): User
    {
        $session = $request->cookies->get(Authenticator::SESSION_COOKIE);
        $user = is_string($session) && $session !== '' ? $this->restore->administrator($session) : null;

        return $user ?? throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in with the administrator account created for this installation.');
    }

    /**
     * @throws OperationConflict
     */
    private function signIn(Request $request): Response
    {
        $body = JsonBody::decode($request);
        $email = is_string($body['email'] ?? null) ? $body['email'] : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $services = $this->restore->services();
        $throttle = $services->loginThrottle();
        $key = LoginThrottle::key($email, $request->getClientIp() ?? '');
        $retryAfter = $throttle->retryAfter($key);

        if ($retryAfter > 0) {
            throw new HttpError(Response::HTTP_TOO_MANY_REQUESTS, 'Too many failed sign-in attempts. Try again later.', ['retryAfter' => $retryAfter]);
        }

        $secret = $this->restore->signIn($email, $password);

        if ($secret === null) {
            $throttle->recordFailure($key);

            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'The email or the password is not correct.');
        }

        $throttle->clear($key);
        $response = $this->answer($request, $this->restore->job(), $this->packages->all());
        $response->headers->setCookie(SessionCookie::create($request, $secret, $services->clock->now()));

        return $response;
    }

    /**
     * @throws OperationConflict
     * @throws InstallationInProgress
     */
    private function finished(Request $request): JsonResponse
    {
        $this->restore->finish();

        return $this->answer($request, null);
    }

    /**
     * The restore as the installer page shows it: the job, whether the
     * installation is done, and, when asked, the packages to choose from.
     *
     * @param  list<array<string, mixed>>|null  $packages
     */
    private function answer(Request $request, ?Job $job, ?array $packages = null): JsonResponse
    {
        $installed = ! $this->restore->isPending();

        return new JsonResponse([
            'job' => $job?->toArray(),
            'installed' => $installed,
            'adminUrl' => $request->getBasePath() . '/admin/',
            ...($packages === null ? [] : ['packages' => $packages]),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}

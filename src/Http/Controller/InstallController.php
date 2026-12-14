<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SessionCookie;
use Croon\Install\AlreadyInstalled;
use Croon\Install\InstallationInProgress;
use Croon\Install\Installer;
use Croon\Install\InstallPasswordThrottle;
use Croon\Install\InstallRequest;
use Croon\Install\PackageRestore;
use Croon\Install\RestorePending;
use Croon\Operations\OperationConflict;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the installation from the installer form, recording the address it
 * was reached by as the panel's (`MailSettings::$panelUrl`). Installing
 * from a package needs the password it was made with, whose wrong guesses
 * are throttled by address (`InstallPasswordThrottle`); it also signs the new administrator
 * in, so the installer page can drive the restore
 * (`InstallRestoreController`), and starts it.
 */
final readonly class InstallController implements Controller
{
    public function __construct(
        private Installer $installer,
        private PackageRestore $restore,
        private InstallPasswordThrottle $throttle,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($this->installer->isInstalled()) {
            throw new HttpError(Response::HTTP_CONFLICT, 'Croon is already installed.');
        }

        $address = $request->getClientIp() ?? '';
        $now = new DateTimeImmutable();

        try {
            $install = InstallRequest::fromArray(JsonBody::decode($request));
            $retryAfter = $install->package === null ? 0 : $this->throttle->retryAfter($address, $now);

            if ($retryAfter > 0) {
                throw new HttpError(Response::HTTP_TOO_MANY_REQUESTS, 'Too many wrong package passwords. Try again later.', ['retryAfter' => $retryAfter]);
            }

            $this->installer->install($install, $request->getSchemeAndHttpHost() . $request->getBasePath());
        } catch (ValidationFailed $exception) {
            if (($exception->errors['packagePassword'] ?? null) === 'invalid') {
                $this->throttle->recordFailure($address, $now);
            }

            throw new HttpError(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Some fields are invalid.',
                ['errors' => $exception->errors],
            );
        } catch (AlreadyInstalled) {
            throw new HttpError(Response::HTTP_CONFLICT, 'Croon is already installed.');
        } catch (RestorePending) {
            throw new HttpError(Response::HTTP_CONFLICT, 'A package is being restored into this installation.', ['reason' => 'restore_pending']);
        } catch (InstallationInProgress) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Another installation is running. Try again.');
        }

        $adminUrl = $request->getBasePath() . '/admin/';

        if ($install->package === null) {
            return new JsonResponse(['adminUrl' => $adminUrl], Response::HTTP_CREATED);
        }

        $this->throttle->clear($address);
        $secret = $this->restore->signIn($install->adminEmail, $install->adminPassword) ?? throw new LogicException('The new administrator could not sign in.');
        $services = $this->restore->services();
        $user = $services->sessions()->resolve($secret) ?? throw new LogicException('The new session does not resolve.');
        $error = null;

        // The restore page offers the packages again when this one could not start.
        try {
            $job = $this->restore->start($install->package, $install->packagePassword, $services->authenticator()->person($user))->toArray();
        } catch (OperationConflict $exception) {
            [$job, $error] = [null, $exception->reason];
        } catch (ValidationFailed $exception) {
            [$job, $error] = [null, (string) (array_values($exception->errors)[0] ?? 'invalid')];
        } catch (InstallationInProgress) {
            [$job, $error] = [null, 'install_in_progress'];
        }

        $response = new JsonResponse(['adminUrl' => $adminUrl, 'restoring' => true, 'job' => $job, 'error' => $error], Response::HTTP_CREATED);
        $response->headers->setCookie(SessionCookie::create($request, $secret, $services->clock->now()));

        return $response;
    }
}

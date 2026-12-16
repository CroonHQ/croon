<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Config\DatabaseConfig;
use Croon\Config\DatabaseDriver;
use Croon\Config\Environment;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Install\ExposureProbe;
use Croon\Install\InstallPackages;
use Croon\Install\PendingInstallation;
use Croon\Install\ProjectFiles;
use Croon\Install\Requirement;
use Croon\Install\Requirements;
use Croon\Users\PasswordRules;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the installer what the server offers: requirement results, URLs that
 * must not be reachable, the choices for the installation form, how many
 * packages wait in `storage/packages/` (moved there first from the root,
 * where they may be uploaded too; what they hold needs their password, see
 * `InstallPackagesController`), and whether a package is being restored
 * (then the installer goes on with it instead), why the example project
 * cannot be added (`exampleUnavailable`: `zlib_missing`,
 * `media_not_writable`, or `schema_has_project`), and what `schema/`
 * already holds (`project`: its models and records of initial data, or null).
 */
final readonly class InstallStatusController implements Controller
{
    public function __construct(
        private bool $installed,
        private Requirements $requirements,
        private ExposureProbe $probe,
        private InstallPackages $packages,
        private PendingInstallation $pending,
        private ?string $exampleUnavailable,
        private ProjectFiles $project,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($this->installed) {
            throw new HttpError(Response::HTTP_CONFLICT, 'Croon is already installed.');
        }

        $this->packages->collect();

        return new JsonResponse([
            'requirements' => array_map(
                static fn(Requirement $requirement): array => $requirement->toArray(),
                $this->requirements->check(),
            ),
            'privatePaths' => $this->probe->prepare(),
            'environments' => array_column(Environment::cases(), 'value'),
            'drivers' => array_values(array_map(
                static fn(DatabaseDriver $driver): string => $driver->value,
                array_filter(DatabaseDriver::cases(), static fn(DatabaseDriver $driver): bool => $driver->isAvailable()),
            )),
            'defaults' => ['prefix' => DatabaseConfig::DEFAULT_PREFIX],
            'passwordMinLength' => PasswordRules::MINIMUM_LENGTH,
            'packageCount' => $this->packages->count(),
            'restoring' => $this->pending->exists(),
            'example' => $this->exampleUnavailable === null,
            'exampleUnavailable' => $this->exampleUnavailable,
            'project' => $this->project->summary(),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}

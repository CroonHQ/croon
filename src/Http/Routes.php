<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Backups\BackupStore;
use Croon\Content\Scheduling\SchedulerKey;
use Croon\Deploys\DeployReportKey;
use Croon\Http\Controller\AccountLinkController;
use Croon\Http\Controller\AdminOperationController;
use Croon\Http\Controller\BackupDownloadController;
use Croon\Http\Controller\ContentController;
use Croon\Http\Controller\DeployReportController;
use Croon\Http\Controller\HealthController;
use Croon\Http\Controller\InstallController;
use Croon\Http\Controller\InstallPackagesController;
use Croon\Http\Controller\InstallRestoreController;
use Croon\Http\Controller\InstallStatusController;
use Croon\Http\Controller\LoginController;
use Croon\Http\Controller\LogoutController;
use Croon\Http\Controller\McpController;
use Croon\Http\Controller\MediaController;
use Croon\Http\Controller\OAuthMetadataController;
use Croon\Http\Controller\OAuthRegisterController;
use Croon\Http\Controller\OAuthTokenController;
use Croon\Http\Controller\OpenApiController;
use Croon\Http\Controller\PackageDownloadController;
use Croon\Http\Controller\PasswordResetController;
use Croon\Http\Controller\ProjectController;
use Croon\Http\Controller\ProjectLogoController;
use Croon\Http\Controller\PublicEndpointController;
use Croon\Http\Controller\RecoveryController;
use Croon\Http\Controller\RootController;
use Croon\Http\Controller\SchedulerController;
use Croon\Http\Controller\ShellController;
use Croon\Http\Controller\SyncController;
use Croon\Http\Controller\UploadController;
use Croon\Media\Upload;
use Croon\Media\Variant;
use Croon\Packages\PackageStore;
use Croon\Project\Logo;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Route table of the HTTP layer. Each route names its controller class; the
 * controller is built only after the route matches.
 */
final class Routes
{
    /** Route attribute naming the single-page app a shell route serves. */
    public const string APP = '_app';

    public const string PANEL = 'panel';

    public const string INSTALLER = 'installer';

    /** The MCP endpoint, which OAuth tokens are issued for. */
    public const string MCP = '/api/mcp';

    /** Where files arrive in chunks; a chunk goes to this path and its upload's ID. */
    public const string UPLOADS = '/api/admin/uploads';

    /** The panel page where a person agrees to connect an agent. */
    public const string AUTHORIZE = '/admin/authorize';

    public const string OAUTH_TOKEN = '/api/oauth/token';

    public const string OAUTH_REGISTER = '/api/oauth/register';

    /** An operation's name: words joined by dots, the first an extension's name when it is one's. */
    public const string OPERATION_NAME = '[a-z][a-zA-Z0-9]*(?:\.[a-z][a-zA-Z0-9]*)+';

    /** The name of a package's public endpoint: lowercase words joined by hyphens. */
    public const string PUBLIC_ENDPOINT_NAME = '[a-z]+(?:-[a-z]+)*';

    /** Route attribute naming the public endpoint a request reached. */
    public const string ENDPOINT = 'endpoint';

    public static function create(): RouteCollection
    {
        $routes = self::core();
        $taken = implode('|', self::apiNames($routes));

        // Last, so every route of the core matches first; a name the core
        // uses never reaches it, so a method the core refuses stays refused.
        $routes->add('api.public', new Route(
            path: '/api/{endpoint}/{path}',
            defaults: [Kernel::CONTROLLER => PublicEndpointController::class, 'path' => ''],
            requirements: ['endpoint' => '(?!(?:' . $taken . ')(?:/|$))' . self::PUBLIC_ENDPOINT_NAME, 'path' => '.*'],
            methods: ['GET', 'HEAD', 'POST', 'OPTIONS'],
        ));

        return $routes;
    }

    /**
     * Whether `$path` is one sites call from the browser: the Content API,
     * the sync API, or a package's public endpoint. What Croon answers
     * there without running the route (maintenance) carries CORS headers
     * too, so a site can read why.
     */
    public static function servesSites(string $path): bool
    {
        if (preg_match('#^/api/(?:content|sync)(?:/|$)#', $path) === 1) {
            return true;
        }

        return preg_match('#^/api/(' . self::PUBLIC_ENDPOINT_NAME . ')(?:/|$)#', $path, $match) === 1
            && ! in_array($match[1], self::reservedApiNames(), true);
    }

    /**
     * The first segments of the core's own `/api/…` addresses, which no
     * package's public endpoint may take.
     *
     * @return list<string>
     */
    public static function reservedApiNames(): array
    {
        return self::apiNames(self::core());
    }

    /**
     * @return list<string>
     */
    private static function apiNames(RouteCollection $routes): array
    {
        $names = [];

        foreach ($routes as $route) {
            if (preg_match('#^/api/([a-z-]+)#', $route->getPath(), $match) === 1) {
                $names[$match[1]] = $match[1];
            }
        }

        return array_values($names);
    }

    private static function core(): RouteCollection
    {
        $routes = new RouteCollection();
        $read = ['GET', 'HEAD'];

        $routes->add('root', new Route('/', [Kernel::CONTROLLER => RootController::class], methods: $read));

        $routes->add('api.health', new Route('/api/health', [Kernel::CONTROLLER => HealthController::class], methods: $read));
        $routes->add('api.install.status', new Route('/api/install', [Kernel::CONTROLLER => InstallStatusController::class], methods: $read));
        $routes->add('api.install', new Route('/api/install', [Kernel::CONTROLLER => InstallController::class], methods: ['POST']));
        $routes->add('api.install.packages', new Route('/api/install/packages', [Kernel::CONTROLLER => InstallPackagesController::class], methods: ['POST']));
        $routes->add('api.install.restore.status', new Route('/api/install/restore', [Kernel::CONTROLLER => InstallRestoreController::class], methods: $read));
        $routes->add('api.install.restore', new Route(
            path: '/api/install/restore/{action}',
            defaults: [Kernel::CONTROLLER => InstallRestoreController::class],
            requirements: ['action' => 'sign-in|run|confirm|cancel|start|finish'],
            methods: ['POST'],
        ));
        $routes->add('api.auth.login', new Route('/api/auth/login', [Kernel::CONTROLLER => LoginController::class], methods: ['POST']));
        $routes->add('api.auth.logout', new Route('/api/auth/logout', [Kernel::CONTROLLER => LogoutController::class], methods: ['POST']));
        $routes->add('api.auth.password_reset', new Route('/api/auth/password-reset', [Kernel::CONTROLLER => PasswordResetController::class], methods: ['POST']));
        $routes->add('api.auth.recover', new Route('/api/auth/recover', [Kernel::CONTROLLER => RecoveryController::class], methods: ['GET', 'POST']));
        $routes->add('api.auth.link', new Route(
            path: '/api/auth/links/{secret}',
            defaults: [Kernel::CONTROLLER => AccountLinkController::class],
            requirements: ['secret' => '[A-Za-z0-9_-]{43}'],
            methods: ['GET', 'HEAD', 'POST'],
        ));
        $routes->add('api.project', new Route('/api/project', [Kernel::CONTROLLER => ProjectController::class], methods: $read));
        $routes->add('api.project.logo', new Route(
            path: '/api/project/logo/{file}',
            defaults: [Kernel::CONTROLLER => ProjectLogoController::class],
            requirements: ['file' => Logo::FILE_PATTERN],
            methods: $read,
        ));
        $routes->add('api.content.site', new Route(
            path: '/api/content',
            defaults: [Kernel::CONTROLLER => ContentController::class, 'model' => ''],
            methods: ['GET', 'HEAD', 'OPTIONS'],
        ));
        $routes->add('api.sync', new Route(
            path: '/api/sync',
            defaults: [Kernel::CONTROLLER => SyncController::class],
            methods: ['GET', 'HEAD', 'OPTIONS'],
        ));
        $routes->add('api.content', new Route(
            path: '/api/content/{model}/{id}',
            defaults: [Kernel::CONTROLLER => ContentController::class, 'id' => ''],
            requirements: ['model' => '[a-z][a-zA-Z0-9]*', 'id' => '[0-9a-f-]{36}|'],
            methods: ['GET', 'HEAD', 'OPTIONS'],
        ));
        $routes->add('api.scheduler', new Route(
            path: '/api/scheduler/{key}',
            defaults: [Kernel::CONTROLLER => SchedulerController::class],
            requirements: ['key' => SchedulerKey::PATTERN],
            methods: ['GET', 'HEAD', 'POST'],
        ));
        $routes->add('api.deploys.report', new Route(
            path: '/api/deploys/{id}/reports/{key}',
            defaults: [Kernel::CONTROLLER => DeployReportController::class],
            requirements: ['id' => '[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}', 'key' => DeployReportKey::PATTERN],
            methods: ['POST'],
        ));
        $routes->add('api.mcp', new Route(self::MCP, [Kernel::CONTROLLER => McpController::class], methods: ['POST']));
        // What OAuth clients read first, at the addresses they look for
        // them: beside the endpoint's path and at the root.
        $metadata = [
            'oauth.resource' => ['/.well-known/oauth-protected-resource', OAuthMetadataController::RESOURCE],
            'oauth.resource.mcp' => ['/.well-known/oauth-protected-resource' . self::MCP, OAuthMetadataController::RESOURCE],
            'oauth.server' => ['/.well-known/oauth-authorization-server', OAuthMetadataController::SERVER],
            'oauth.server.openid' => ['/.well-known/openid-configuration', OAuthMetadataController::SERVER],
        ];

        foreach ($metadata as $name => [$path, $document]) {
            $routes->add($name, new Route($path, [Kernel::CONTROLLER => OAuthMetadataController::class, OAuthMetadataController::DOCUMENT => $document], methods: $read));
        }

        $routes->add('oauth.register', new Route(self::OAUTH_REGISTER, [Kernel::CONTROLLER => OAuthRegisterController::class], methods: ['POST']));
        $routes->add('oauth.token', new Route(self::OAUTH_TOKEN, [Kernel::CONTROLLER => OAuthTokenController::class], methods: ['POST']));
        $routes->add('api.admin.openapi', new Route('/api/admin/openapi.json', [Kernel::CONTROLLER => OpenApiController::class], methods: $read));
        $routes->add('api.uploads', new Route(self::UPLOADS, [Kernel::CONTROLLER => UploadController::class, 'id' => ''], methods: ['POST']));
        $routes->add('api.upload', new Route(
            path: self::UPLOADS . '/{id}',
            defaults: [Kernel::CONTROLLER => UploadController::class],
            requirements: ['id' => Upload::ID_PATTERN],
            methods: ['GET', 'HEAD', 'POST', 'DELETE'],
        ));
        $routes->add('api.backup', new Route(
            path: '/api/admin/backups/{file}',
            defaults: [Kernel::CONTROLLER => BackupDownloadController::class],
            requirements: ['file' => BackupStore::FILE_PATTERN],
            methods: $read,
        ));
        $routes->add('api.package', new Route(
            path: '/api/admin/packages/{file}',
            defaults: [Kernel::CONTROLLER => PackageDownloadController::class],
            requirements: ['file' => PackageStore::FILE_PATTERN],
            methods: $read,
        ));
        // Media files that are not where an address says: derived images not
        // made yet, and addresses of earlier revisions. The web server serves
        // the files that exist.
        $asset = ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'];
        $revision = ['revision' => 'r[1-9][0-9]{0,8}'];
        $routes->add('media.derived', new Route(
            path: '/media/{id}/{revision}/{variant}/{file}',
            defaults: [Kernel::CONTROLLER => MediaController::class],
            requirements: $asset + $revision + ['variant' => Variant::SEGMENT_PATTERN, 'file' => '[a-z0-9-]+\\.(?:webp|jpg|png|avif)'],
            methods: $read,
        ));
        $routes->add('media.original', new Route(
            path: '/media/{id}/{revision}/{file}',
            defaults: [Kernel::CONTROLLER => MediaController::class, 'variant' => ''],
            requirements: $asset + $revision + ['file' => '[a-z0-9-]+\\.[a-z0-9]{1,16}(?:\\.bin)?'],
            methods: $read,
        ));
        $routes->add('media.unrevised', new Route(
            path: '/media/{id}/{file}',
            defaults: [Kernel::CONTROLLER => MediaController::class, 'variant' => '', 'revision' => ''],
            requirements: $asset + ['file' => '[a-z0-9-]+\\.[a-z0-9]{1,16}'],
            methods: $read,
        ));
        $routes->add('api.admin', new Route(
            path: '/api/admin/{operation}',
            defaults: [Kernel::CONTROLLER => AdminOperationController::class],
            requirements: ['operation' => self::OPERATION_NAME],
            methods: ['POST'],
        ));

        foreach (['/admin' => self::PANEL, '/install' => self::INSTALLER] as $prefix => $app) {
            $routes->add($app, new Route(
                path: $prefix . '/{path}',
                defaults: [Kernel::CONTROLLER => ShellController::class, self::APP => $app, 'path' => ''],
                requirements: ['path' => '.*'],
                methods: $read,
            ));
        }

        return $routes;
    }
}

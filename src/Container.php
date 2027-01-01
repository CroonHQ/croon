<?php

declare(strict_types=1);

namespace Croon;

use Croon\Auth\Actor;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\Authenticator;
use Croon\Auth\LoginThrottle;
use Croon\Auth\SessionStore;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupDownloads;
use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Backups\ContentCounter;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Content\ActorNames;
use Croon\Content\ChangeOrigin;
use Croon\Content\ContentReader;
use Croon\Content\ContentSummary;
use Croon\Content\ContentTokenRepository;
use Croon\Content\History\RevisionRepository;
use Croon\Content\MissingTranslations;
use Croon\Content\PendingRecords;
use Croon\Content\Query\RecordQuery;
use Croon\Content\RecordCopy;
use Croon\Content\RecordPresenter;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValidity;
use Croon\Content\RecordValues;
use Croon\Content\Scheduling\SchedulePresenter;
use Croon\Content\Scheduling\ScheduleRepository;
use Croon\Content\Scheduling\ScheduleRunner;
use Croon\Content\Scheduling\ScheduleTrigger;
use Croon\Content\Submissions;
use Croon\Content\TypeScript\SiteTypes;
use Croon\Content\UniqueValues;
use Croon\Content\UploadedValues;
use Croon\Database\Connection;
use Croon\Database\Migrator;
use Croon\Database\SettingsTable;
use Croon\Deploys\BuildReports;
use Croon\Deploys\DeployBuildRepository;
use Croon\Deploys\DeployRepository;
use Croon\Example\ExampleInstaller;
use Croon\Example\ExampleProject;
use Croon\Example\ExampleRemoval;
use Croon\Extension\Catalogs;
use Croon\Extension\Core;
use Croon\Extension\CurlPublicHttp;
use Croon\Extension\Extension;
use Croon\Extension\ExtensionServices;
use Croon\Extension\InstallationServices;
use Croon\Extension\InstalledExtension;
use Croon\Extension\LoadedPackage;
use Croon\Extension\LoadsExtensions;
use Croon\Extension\PrivateFileStore;
use Croon\Extension\ProLoader;
use Croon\Extension\ProRefused;
use Croon\Extension\ProStatus;
use Croon\Extension\PublicHttp;
use Croon\Extension\RecordWatcher;
use Croon\Extension\WatchedRecords;
use Croon\Http\Routes;
use Croon\Jobs\ConvertingModels;
use Croon\Jobs\FieldConversionJob;
use Croon\Jobs\JobHandlers;
use Croon\Jobs\JobRepository;
use Croon\Jobs\ModelDeletionJob;
use Croon\Jobs\RecordConversion;
use Croon\Jobs\RecordDeletion;
use Croon\Jobs\SchemaApplyJob;
use Croon\License\LicenseFile;
use Croon\License\LicenseService;
use Croon\License\ProLicense;
use Croon\Log\ErrorLogLogger;
use Croon\Mail\Mailer;
use Croon\Mail\MailSettingsRepository;
use Croon\Mail\Outbox;
use Croon\Mail\TransportMailer;
use Croon\Mcp\McpServer;
use Croon\Media\AssetFolderRepository;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetPresenter;
use Croon\Media\AssetRepository;
use Croon\Media\AssetUsage;
use Croon\Media\ChunkedUploads;
use Croon\Media\CurlFileDownloader;
use Croon\Media\DerivedImages;
use Croon\Media\FileDownloader;
use Croon\Media\FileTypes;
use Croon\Media\ImageLimits;
use Croon\Media\ImageProcessors;
use Croon\Media\MediaFiles;
use Croon\Media\MetadataStripper;
use Croon\Media\Placeholders;
use Croon\Media\RemoteFiles;
use Croon\Media\SampleImages;
use Croon\Media\SvgSanitizer;
use Croon\Media\UploadLimits;
use Croon\Media\UploadTickets;
use Croon\Media\WorkingCopies;
use Croon\OAuth\AgentConnections;
use Croon\OAuth\AuthorizationCodes;
use Croon\OAuth\ClientDocuments;
use Croon\OAuth\CurlClientDocuments;
use Croon\OAuth\OAuthClients;
use Croon\Operations\Account\ChangePassword;
use Croon\Operations\Account\GetCurrentActor;
use Croon\Operations\Account\GetPreferences;
use Croon\Operations\Account\UpdatePreferences;
use Croon\Operations\Account\UpdateProfile;
use Croon\Operations\Assets\CreateAsset;
use Croon\Operations\Assets\CreateAssetFolder;
use Croon\Operations\Assets\CreateAssetFromUrl;
use Croon\Operations\Assets\DeleteAsset;
use Croon\Operations\Assets\DeleteAssetFolder;
use Croon\Operations\Assets\GetAsset;
use Croon\Operations\Assets\ListAssetFolders;
use Croon\Operations\Assets\ListAssets;
use Croon\Operations\Assets\ListAssetUsage;
use Croon\Operations\Assets\MoveAssetFolder;
use Croon\Operations\Assets\MoveAssets;
use Croon\Operations\Assets\RenameAssetFolder;
use Croon\Operations\Assets\ReplaceAsset;
use Croon\Operations\Assets\UpdateAsset;
use Croon\Operations\Backups\CancelBackup;
use Croon\Operations\Backups\CreateBackup;
use Croon\Operations\Backups\DeleteBackup;
use Croon\Operations\Backups\ListBackups;
use Croon\Operations\Backups\RestoreBackup;
use Croon\Operations\Backups\RunBackup;
use Croon\Operations\Backups\UploadBackup;
use Croon\Operations\Backups\VerifyBackup;
use Croon\Operations\Catalog;
use Croon\Operations\Connections\AuthorizeConnection;
use Croon\Operations\Connections\ListConnections;
use Croon\Operations\Connections\PrepareConnection;
use Croon\Operations\Connections\RevokeConnection;
use Croon\Operations\ContentApi\QueryContent;
use Croon\Operations\ContentTokens\CreateContentToken;
use Croon\Operations\ContentTokens\ListContentTokens;
use Croon\Operations\ContentTokens\RevokeContentToken;
use Croon\Operations\Dashboard\GetDashboard;
use Croon\Operations\Deploys\CreateDeploy;
use Croon\Operations\Deploys\DeleteDeploy;
use Croon\Operations\Deploys\GetDeployStatus;
use Croon\Operations\Deploys\ListDeploys;
use Croon\Operations\Deploys\RunDeploy;
use Croon\Operations\Deploys\UpdateDeploy;
use Croon\Operations\Describe\DescribeOperations;
use Croon\Operations\Engine;
use Croon\Operations\Example\GetExample;
use Croon\Operations\Example\RemoveExample;
use Croon\Operations\Jobs\CancelJob;
use Croon\Operations\Jobs\ConfirmJob;
use Croon\Operations\Jobs\GetJob;
use Croon\Operations\Jobs\ListJobs;
use Croon\Operations\Jobs\RunJob;
use Croon\Operations\License\ActivateLicense;
use Croon\Operations\License\GetLicense;
use Croon\Operations\License\RemoveLicense;
use Croon\Operations\Log\ListOperations;
use Croon\Operations\Mail\GetMailSettings;
use Croon\Operations\Mail\SendTestEmail;
use Croon\Operations\Mail\UpdateMailSettings;
use Croon\Operations\Operation;
use Croon\Operations\OperationLog;
use Croon\Operations\Packages\CancelPackage;
use Croon\Operations\Packages\CreatePackage;
use Croon\Operations\Packages\DeletePackage;
use Croon\Operations\Packages\ImportPackage;
use Croon\Operations\Packages\InspectPackage;
use Croon\Operations\Packages\ListPackages;
use Croon\Operations\Packages\RunPackage;
use Croon\Operations\Packages\UploadPackage;
use Croon\Operations\Previews\CreatePreviewLink;
use Croon\Operations\Previews\GetPreviewSettings;
use Croon\Operations\Previews\UpdatePreviewSettings;
use Croon\Operations\Pro\CancelProInstall;
use Croon\Operations\Pro\CheckPro;
use Croon\Operations\Pro\GetProStatus;
use Croon\Operations\Pro\InstallPro;
use Croon\Operations\Pro\RunProInstall;
use Croon\Operations\Project\DeleteProjectLogo;
use Croon\Operations\Project\GetProjectSettings;
use Croon\Operations\Project\UpdateProjectNote;
use Croon\Operations\Project\UpdateProjectSettings;
use Croon\Operations\Project\UploadProjectLogo;
use Croon\Operations\Records\AddRecordLocale;
use Croon\Operations\Records\CreateRecord;
use Croon\Operations\Records\DeleteRecord;
use Croon\Operations\Records\DuplicateRecord;
use Croon\Operations\Records\GetRecord;
use Croon\Operations\Records\GetRevision;
use Croon\Operations\Records\ListPendingRecords;
use Croon\Operations\Records\ListRecordLinks;
use Croon\Operations\Records\ListRecords;
use Croon\Operations\Records\ListRevisions;
use Croon\Operations\Records\ListScheduledRecords;
use Croon\Operations\Records\MoveRecord;
use Croon\Operations\Records\PatchRecord;
use Croon\Operations\Records\PublishRecord;
use Croon\Operations\Records\PublishRecords;
use Croon\Operations\Records\RemoveRecordLocale;
use Croon\Operations\Records\RestoreRevision;
use Croon\Operations\Records\ScheduleRecord;
use Croon\Operations\Records\UnpublishRecord;
use Croon\Operations\Records\UnscheduleRecord;
use Croon\Operations\Records\UpdateRecord;
use Croon\Operations\Roles\ListRoles;
use Croon\Operations\Samples\DeleteSamples;
use Croon\Operations\Samples\GenerateSamples;
use Croon\Operations\Samples\KeepAllSamples;
use Croon\Operations\Samples\KeepSamples;
use Croon\Operations\Samples\ListSamples;
use Croon\Operations\Scheduler\GetScheduler;
use Croon\Operations\Schema\ApplySchema;
use Croon\Operations\Schema\CheckLocale;
use Croon\Operations\Schema\ConvertField;
use Croon\Operations\Schema\CreateField;
use Croon\Operations\Schema\CreateModel;
use Croon\Operations\Schema\DeleteField;
use Croon\Operations\Schema\DeleteModel;
use Croon\Operations\Schema\GetNavigation;
use Croon\Operations\Schema\GetSchema;
use Croon\Operations\Schema\GetSchemaStatus;
use Croon\Operations\Schema\GetSchemaTypes;
use Croon\Operations\Schema\ListConversions;
use Croon\Operations\Schema\ListSchemaChanges;
use Croon\Operations\Schema\ListSchemaHistory;
use Croon\Operations\Schema\ReorderFields;
use Croon\Operations\Schema\ReorderModels;
use Croon\Operations\Schema\UpdateField;
use Croon\Operations\Schema\UpdateLocales;
use Croon\Operations\Schema\UpdateModel;
use Croon\Operations\Schema\UpdateNavigation;
use Croon\Operations\Seeders\MarkSeeder;
use Croon\Operations\Seeders\UnmarkSeeder;
use Croon\Operations\Seo\GetSeoDefaults;
use Croon\Operations\Seo\UpdateSeoDefaults;
use Croon\Operations\Sync\GetSyncSettings;
use Croon\Operations\Sync\UpdateSyncSettings;
use Croon\Operations\Tokens\CreateToken;
use Croon\Operations\Tokens\ListTokens;
use Croon\Operations\Tokens\RevokeToken;
use Croon\Operations\Updates\CancelUpdate;
use Croon\Operations\Updates\CheckForUpdates;
use Croon\Operations\Updates\ConfirmUpdate;
use Croon\Operations\Updates\GetUpdateStatus;
use Croon\Operations\Updates\RunUpdate;
use Croon\Operations\Updates\StartUpdate;
use Croon\Operations\Updates\UploadUpdate;
use Croon\Operations\Uploads\StartUpload;
use Croon\Operations\Users\DeleteUser;
use Croon\Operations\Users\ListUsers;
use Croon\Operations\Webhooks\CreateWebhook;
use Croon\Operations\Webhooks\DeleteWebhook;
use Croon\Operations\Webhooks\ListDeliveries;
use Croon\Operations\Webhooks\ListWebhooks;
use Croon\Operations\Webhooks\MoveWebhookToDeploys;
use Croon\Operations\Webhooks\RedeliverWebhook;
use Croon\Operations\Webhooks\TestWebhook;
use Croon\Operations\Webhooks\UpdateWebhook;
use Croon\Packages\ContentImport;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageDownloads;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageImports;
use Croon\Packages\PackageRelease;
use Croon\Packages\PackageStore;
use Croon\Packages\PeoplePart;
use Croon\Packages\ProjectSettingsPart;
use Croon\Packages\RecordCheck;
use Croon\Packages\SecretsPart;
use Croon\Packages\TableRows;
use Croon\Previews\PreviewCredentials;
use Croon\Previews\PreviewSettings;
use Croon\Project\LogoFiles;
use Croon\Project\ProjectSettingsEditor;
use Croon\Project\ProjectSettingsRepository;
use Croon\Safeguards\ConfirmationCodes;
use Croon\Safeguards\ConfirmationGrants;
use Croon\Safeguards\DestructiveGate;
use Croon\Schema\Conversions\ConversionPlanner;
use Croon\Schema\LiveSchema;
use Croon\Schema\Migrations\MigrationFiles;
use Croon\Schema\Migrations\MigrationLog;
use Croon\Schema\Migrations\MigrationPlanner;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\PendingChanges;
use Croon\Schema\SchemaApplications;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaLock;
use Croon\Schema\SchemaReader;
use Croon\Schema\SchemaState;
use Croon\Schema\Seeders\PendingSeeders;
use Croon\Schema\Seeders\SeederFiles;
use Croon\Schema\Seeders\SeederLog;
use Croon\Schema\Seeders\SeederRunner;
use Croon\Schema\Seeders\SeederWriter;
use Croon\Schema\StartingSchema;
use Croon\Seo\SeoDefaultsEditor;
use Croon\Support\Clock;
use Croon\Support\SecretBox;
use Croon\Support\SystemClock;
use Croon\Sync\ChangeLog;
use Croon\Sync\SyncReader;
use Croon\Sync\SyncSettings;
use Croon\Update\CodeSwap;
use Croon\Update\HttpClient;
use Croon\Update\Maintenance;
use Croon\Update\NativeHttpClient;
use Croon\Update\ProChecker;
use Croon\Update\ProInstaller;
use Croon\Update\ReleaseInstaller;
use Croon\Update\ReleaseKeys;
use Croon\Update\ReleaseSignature;
use Croon\Update\UpdateChecker;
use Croon\Update\UpdateRequirements;
use Croon\Update\UpdateStore;
use Croon\Users\AccountLinks;
use Croon\Users\PasswordHasher;
use Croon\Users\PasswordResets;
use Croon\Users\PersonalAccount;
use Croon\Users\PersonalPreferences;
use Croon\Users\PersonDeletion;
use Croon\Users\PreferencesRepository;
use Croon\Users\Recovery;
use Croon\Users\RoleAdministration;
use Croon\Users\RoleRepository;
use Croon\Users\Roles;
use Croon\Users\SignInLimit;
use Croon\Users\UserAdministration;
use Croon\Users\UserLinks;
use Croon\Users\UserRepository;
use Croon\Webhooks\CurlWebhookTransport;
use Croon\Webhooks\DeliveryRepository;
use Croon\Webhooks\DnsHostResolver;
use Croon\Webhooks\HostResolver;
use Croon\Webhooks\UrlGuard;
use Croon\Webhooks\WebhookQueue;
use Croon\Webhooks\WebhookRepository;
use Croon\Webhooks\WebhookSender;
use Croon\Webhooks\WebhookTransport;
use Random\Randomizer;
use Throwable;

/**
 * Builds the services of one request, each on first use, so a request that
 * never touches the database never opens it. Wiring is written out by hand:
 * every dependency is visible here, with no reflection or configuration.
 */
final class Container
{
    /** The most a request spends on placeholders after its response is finished. */
    private const float PLACEHOLDER_SECONDS = 5;

    private ?Config $config = null;

    private ?Connection $connection = null;

    private ?Catalogs $catalogs = null;

    private ?ProStatus $pro = null;

    private ?WebhookQueue $webhookQueue = null;

    private ?Outbox $outbox = null;

    /** Whether changes are told to webhooks; not while a package is restored. */
    private bool $notifies = true;

    /**
     * @param  HttpClient  $http  outbound requests, for checking for and downloading releases
     * @param  WebhookTransport  $webhookTransport  sends webhook requests
     * @param  HostResolver  $hostResolver  where webhook URLs point, for their guard
     * @param  PasswordHasher  $passwords  how people's passwords are hashed
     * @param  Mailer  $mailer  sends email with the mail settings
     * @param  ClientDocuments  $clientDocuments  reads the metadata documents of OAuth clients
     * @param  FileDownloader  $downloader  fetches the files added to the media library from an address
     * @param  list<LoadedPackage>  $packages  what the installation loads besides the core, registered after it (and after Pro and its extensions)
     * @param  PublicHttp|null  $publicHttp  the requests packages make to the public internet; by default through the URL guard (`publicHttp()`)
     */
    public function __construct(
        public readonly Paths $paths,
        public readonly Clock $clock = new SystemClock(),
        public readonly HttpClient $http = new NativeHttpClient(),
        public readonly WebhookTransport $webhookTransport = new CurlWebhookTransport(),
        public readonly HostResolver $hostResolver = new DnsHostResolver(),
        public readonly PasswordHasher $passwords = new PasswordHasher(),
        public readonly Mailer $mailer = new TransportMailer(),
        public readonly ClientDocuments $clientDocuments = new CurlClientDocuments(),
        public readonly FileDownloader $downloader = new CurlFileDownloader(),
        private readonly array $packages = [],
        private readonly ?PublicHttp $publicHttp = null,
    ) {}

    public function installed(): bool
    {
        return $this->configFile()->exists();
    }

    /**
     * The services of this installation restoring a package, on `$config`
     * before config.php holds it: it works on the settings it will have,
     * and is marked installed only at the end (see
     * `Croon\Install\PackageRestore`). What it restores is no change to
     * tell anyone, so nothing is queued for webhooks or deploys, whose
     * restored addresses may still be the source installation's.
     */
    public function restoring(Config $config): self
    {
        $container = new self($this->paths, $this->clock, $this->http, $this->webhookTransport, $this->hostResolver, $this->passwords, $this->mailer, $this->clientDocuments, $this->downloader, $this->packages, $this->publicHttp);
        $container->config = $config;
        $container->notifies = false;

        return $container;
    }

    /**
     * The services of an installation the installer is making, on the
     * settings config.php will hold and on the installer's own database
     * connection, so what they write is kept or undone with the
     * administrator (see `Croon\Install\Installer`). Like a restore, what
     * they write is no change to tell anyone.
     */
    public function installing(Config $config, Connection $connection): self
    {
        $container = $this->restoring($config);
        $container->connection = $connection;

        return $container;
    }

    public function config(): Config
    {
        return $this->config ??= $this->configFile()->read();
    }

    /**
     * The installation's database, with Croon's own tables up to date.
     */
    public function connection(): Connection
    {
        if ($this->connection === null) {
            $this->connection = Connection::open($this->config()->database, $this->paths->root);
            (new Migrator($this->connection, $this->catalogs()->migrations()))->migrateIfPending($this->paths->storage('migrate.lock'));
        }

        return $this->connection;
    }

    public function users(): UserRepository
    {
        return new UserRepository($this->connection(), $this->clock, $this->passwords);
    }

    public function sessions(): SessionStore
    {
        return new SessionStore($this->connection(), $this->users(), $this->clock);
    }

    public function tokens(): ApiTokenRepository
    {
        return new ApiTokenRepository($this->connection(), $this->clock);
    }

    public function loginThrottle(): LoginThrottle
    {
        return new LoginThrottle($this->connection(), $this->clock);
    }

    public function authenticator(): Authenticator
    {
        return new Authenticator($this->sessions(), $this->tokens(), $this->users(), $this->roles(), $this->agentConnections(), $this->clock, $this->signInLimit());
    }

    /**
     * Regaining access through the file `storage/recover`.
     */
    public function recovery(): Recovery
    {
        return new Recovery($this->paths->storage('recover'), $this->users(), $this->sessions(), $this->agentConnections(), $this->signInLimit(), $this->clock);
    }

    /**
     * Who may sign in: one person, unless Pro allows a team.
     */
    public function signInLimit(): SignInLimit
    {
        return new SignInLimit($this->users(), new SettingsTable($this->connection(), $this->clock), $this->catalogs()->teamAccess());
    }

    /**
     * The agents people connected by signing in (OAuth).
     */
    public function agentConnections(): AgentConnections
    {
        return new AgentConnections($this->connection());
    }

    /**
     * The OAuth clients that ask to be connected, registered here or
     * known by their metadata document.
     */
    public function oauthClients(): OAuthClients
    {
        return new OAuthClients($this->connection(), $this->urlGuard(), $this->clientDocuments);
    }

    /**
     * The codes people's consent turns into, which clients exchange for
     * tokens.
     */
    public function authorizationCodes(): AuthorizationCodes
    {
        return new AuthorizationCodes($this->connection());
    }

    /**
     * Built-in and custom roles, by the IDs stored for people and tokens.
     */
    public function roles(): Roles
    {
        return new Roles($this->customRoles());
    }

    public function customRoles(): RoleRepository
    {
        return new RoleRepository($this->connection(), $this->clock);
    }

    public function userLinks(): UserLinks
    {
        return new UserLinks($this->connection(), $this->clock);
    }

    public function accountLinks(): AccountLinks
    {
        return new AccountLinks($this->users(), $this->userLinks(), $this->sessions(), $this->agentConnections());
    }

    /**
     * What admins do with people, also behind the password resets people
     * ask for themselves.
     */
    public function userAdministration(): UserAdministration
    {
        return new UserAdministration($this->users(), $this->userLinks(), $this->sessions(), $this->roles(), new PersonDeletion($this->connection()), $this->signInLimit());
    }

    /**
     * What admins do with custom roles.
     */
    public function roleAdministration(): RoleAdministration
    {
        return new RoleAdministration($this->customRoles(), $this->users(), $this->tokens(), $this->agentConnections(), $this->clock, $this->catalogs()->roleLanguages());
    }

    public function preferences(): PreferencesRepository
    {
        return new PreferencesRepository($this->connection(), $this->clock);
    }

    /**
     * The mail settings, with the SMTP password encrypted with the
     * installation's secret.
     */
    public function mailSettings(): MailSettingsRepository
    {
        return MailSettingsRepository::withSecret($this->connection(), $this->clock, $this->config()->secret, $this->paths->storage());
    }

    /**
     * The request's outbox, one for the whole request: what it queues is
     * sent after the response.
     */
    public function outbox(): Outbox
    {
        return $this->outbox ??= new Outbox($this->mailer, new ErrorLogLogger());
    }

    public function passwordResets(): PasswordResets
    {
        return new PasswordResets(
            $this->users(),
            $this->userAdministration(),
            $this->preferences(),
            $this->authenticator(),
            $this->operationLog(),
            $this->connection(),
            $this->outbox(),
            $this->clock,
            $this->signInLimit(),
        );
    }

    public function operationLog(): OperationLog
    {
        return new OperationLog($this->connection());
    }

    /**
     * What this installation offers (field types, validations, conversions,
     * migrations, record write rules, and the operations of packages), as
     * the core and then the loaded packages register it: the one place
     * where the catalogs are chosen.
     */
    public function catalogs(): Catalogs
    {
        if ($this->catalogs !== null) {
            return $this->catalogs;
        }

        $this->pro = $this->loadPro();
        $pro = $this->pro->extension;

        if ($pro === null) {
            return $this->catalogs = Catalogs::of(new Core(), ...$this->packages);
        }

        try {
            $extensions = $pro instanceof LoadsExtensions ? $pro->extensions() : [];
        } catch (Throwable) {
            return $this->catalogs = $this->catalogsWithoutPro();
        }

        $this->pro = $this->pro->withExtensions($extensions);

        try {
            return $this->catalogs = Catalogs::of(new Core(), new LoadedPackage(LoadedPackage::PRO, $pro), ...self::loaded($extensions), ...$this->packages);
        } catch (Throwable) {
            return $this->catalogs = $this->catalogsWithout($pro, $extensions);
        }
    }

    /**
     * The catalogs once registering everything failed: with Pro and each
     * extension that registers along with those before it, the others
     * refused with `register_failed`; without Pro when Pro itself fails.
     *
     * @param  list<InstalledExtension>  $extensions
     */
    private function catalogsWithout(Extension $pro, array $extensions): Catalogs
    {
        try {
            $catalogs = Catalogs::of(new Core(), new LoadedPackage(LoadedPackage::PRO, $pro), ...$this->packages);
        } catch (Throwable) {
            return $this->catalogsWithoutPro();
        }

        $kept = [];

        foreach ($extensions as $index => $extension) {
            if ($extension->extension === null) {
                continue;
            }

            $package = new LoadedPackage($extension->name, $extension->extension);

            try {
                $catalogs = Catalogs::of(new Core(), new LoadedPackage(LoadedPackage::PRO, $pro), ...[...$kept, $package], ...$this->packages);
                $kept[] = $package;
            } catch (Throwable) {
                $extensions[$index] = InstalledExtension::refused($extension->name, $extension->version, 'register_failed');
            }
        }

        $this->pro = $this->pro?->withExtensions($extensions);

        return $catalogs;
    }

    /**
     * The catalogs without Pro, which failed as it found its extensions or
     * registered (a name twice, an error of its own): Croon runs without it.
     */
    private function catalogsWithoutPro(): Catalogs
    {
        $this->pro = ProStatus::refused(new ProRefused('register_failed', $this->pro?->version));

        return Catalogs::of(new Core(), ...$this->packages);
    }

    /**
     * The extensions loaded, each by its name.
     *
     * @param  list<InstalledExtension>  $extensions
     * @return list<LoadedPackage>
     */
    private static function loaded(array $extensions): array
    {
        $loaded = [];

        foreach ($extensions as $extension) {
            if ($extension->extension !== null) {
                $loaded[] = new LoadedPackage($extension->name, $extension->extension);
            }
        }

        return $loaded;
    }

    /**
     * Whether this request loaded the Pro package (`pro/`), and why not:
     * read once the catalogs are made, since Pro is refused when it fails
     * to register.
     */
    public function pro(): ProStatus
    {
        $this->catalogs();

        return $this->pro ?? ProStatus::absent();
    }

    /**
     * The contract of the Pro package loaded, which a release of Croon that
     * keeps it loaded offers, or null without one.
     */
    private function proContract(): ?int
    {
        $pro = $this->pro();

        return $pro->state === ProStatus::LOADED ? $pro->contract : null;
    }

    private function loadPro(): ProStatus
    {
        $keys = $this->config !== null || $this->installed() ? $this->config()->updates->keys : [];

        return (new ProLoader($this->paths, new ReleaseSignature(ReleaseKeys::trusted($keys)), Application::VERSION))->load();
    }

    /**
     * Reads models and fields with the field types of this installation.
     */
    public function schemaReader(): SchemaReader
    {
        return new SchemaReader($this->catalogs()->fieldTypes());
    }

    public function schemaFiles(): SchemaFiles
    {
        return new SchemaFiles($this->paths->schema(), $this->schemaReader());
    }

    public function schemaState(): SchemaState
    {
        return new SchemaState($this->connection(), $this->clock);
    }

    public function liveSchema(): LiveSchema
    {
        return new LiveSchema($this->schemaFiles(), $this->schemaState());
    }

    public function previewSettings(): PreviewSettings
    {
        return new PreviewSettings(new SettingsTable($this->connection(), $this->clock));
    }

    /**
     * Credentials with which a site previews drafts for the person who
     * opened the preview.
     */
    public function previewCredentials(): PreviewCredentials
    {
        return new PreviewCredentials($this->config()->secret, $this->clock, $this->authenticator());
    }

    public function contentTokens(): ContentTokenRepository
    {
        return new ContentTokenRepository($this->connection(), $this->clock);
    }

    /**
     * Records, with every write told to the sync API's change log, to
     * webhooks, to the seeder files of records marked as initial data, to
     * records' history, to their schedules, and then to the record watchers of
     * packages.
     */
    public function records(): RecordRepository
    {
        return new RecordRepository($this->connection(), $this->schemaReader()->types(), $this->clock, [
            $this->changeLog(),
            ...($this->notifies ? [$this->webhookQueue()] : []),
            $this->seederWriter(),
            $this->revisions(),
            $this->schedules(),
            ...array_map(fn(RecordWatcher $watcher): WatchedRecords => new WatchedRecords($watcher, fn(): ExtensionServices => $this->extensionServices()), $this->catalogs()->recordWatchers()),
        ], keepsSamples: $this->config()->environment === Environment::Development);
    }

    /**
     * Creates the records of forms, what a site's visitors send through a
     * package's public endpoint.
     */
    public function submissions(): Submissions
    {
        $records = $this->records();
        $types = $this->schemaReader()->types();

        return new Submissions($this->liveSchema(), $records, new RecordValues($types), new UniqueValues($this->connection(), $records, $types), $this->convertingModels(), $this->connection());
    }

    /**
     * What packages are given (`OperationContext::services()`, public
     * endpoints), recording changes to their settings as `$actorId`'s.
     */
    public function extensionServices(string $actorId = Actor::SYSTEM_ID): InstallationServices
    {
        return new InstallationServices($this, $actorId);
    }

    /**
     * What packages' operations are given while `$actor` runs them.
     */
    private function servicesFor(Actor $actor): ExtensionServices
    {
        return $this->extensionServices($actor->id);
    }

    public function revisions(): RevisionRepository
    {
        return new RevisionRepository($this->connection(), $this->settings(), $this->clock);
    }

    public function schedules(): ScheduleRepository
    {
        return new ScheduleRepository($this->connection(), $this->clock);
    }

    /**
     * Starts the scheduler after requests and from its own address, with
     * the time of its last run in `storage/`.
     */
    public function scheduleTrigger(): ScheduleTrigger
    {
        return new ScheduleTrigger($this->paths->storage('scheduler-run'), $this->clock, $this->schedules(), $this->scheduleRunner(...), $this->housekeeping(...));
    }

    /**
     * Removes the packages' work files a day old
     * (`PrivateFiles::workPath()`), then runs the housekeeping packages
     * registered, each on its own, as the `system` actor: one that fails
     * is logged, and the rest still run.
     */
    public function housekeeping(): void
    {
        PrivateFileStore::removeStaleWork($this->paths->storage('private'), $this->clock->now()->modify('-1 day'));

        foreach ($this->catalogs()->housekeeping() as $task) {
            try {
                $task->tidy($this->extensionServices());
            } catch (Throwable $exception) {
                (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);
            }
        }
    }

    /**
     * The scheduler: publication and unpublication through an engine of
     * their own operations, whose writes say they come from a schedule.
     */
    public function scheduleRunner(): ScheduleRunner
    {
        $types = $this->schemaReader()->types();
        $records = $this->records()->withOrigin(ChangeOrigin::Schedule);
        $content = [
            $this->liveSchema(),
            $records,
            new RecordValues($types),
            $types,
            new UniqueValues($this->connection(), $records, $types),
            $this->convertingModels(),
            new ActorNames($this->connection()),
            $this->assets(),
            $this->catalogs()->recordWriteRules(),
        ];
        $engine = new Engine(new Catalog([new PublishRecord(...$content), new UnpublishRecord(...$content)]), $this->connection(), $this->operationLog(), $this->clock, $this->destructiveGate(), $this->publicHttp());

        return new ScheduleRunner($this->schedules(), $records, $engine, $this->authenticator(), $this->clock, new ErrorLogLogger());
    }

    /**
     * Writes the seeder files of records marked as initial data, where
     * schema editing is open.
     */
    public function seederWriter(): SeederWriter
    {
        return new SeederWriter(
            new SeederFiles($this->paths->schema()),
            $this->schemaFiles(),
            $this->schemaState(),
            $this->liveSchema(),
            $this->config()->schemaEditing,
            $this->schemaLock(),
            $this->assets(),
            $this->assetFolders(),
            $this->mediaFiles(),
            new RecordValues($this->schemaReader()->types()),
            $this->connection(),
        );
    }

    /**
     * The lock that makes writes about the schema files take turns.
     */
    public function schemaLock(): SchemaLock
    {
        return new SchemaLock($this->paths->storage('schema.lock'));
    }

    public function assetFolders(): AssetFolders
    {
        return new AssetFolders(new AssetFolderRepository($this->connection()), $this->assets(), $this->clock);
    }

    public function changeLog(): ChangeLog
    {
        return new ChangeLog($this->connection(), new SyncSettings($this->connection(), $this->clock), $this->clock);
    }

    /**
     * Records as the Content API serves them, with absolute asset URLs from
     * `$baseUrl` (the installation's address).
     */
    public function contentReader(string $baseUrl): ContentReader
    {
        $seo = $this->settings()->seoDefaults();

        return new ContentReader(
            $this->records(),
            new RecordQuery($this->connection()),
            $this->schemaReader()->types(),
            $this->assets(),
            $this->assetPresenter($baseUrl),
            $seo,
            $seo->noIndexIn($this->config()->environment),
        );
    }

    public function syncReader(): SyncReader
    {
        return new SyncReader($this->config()->installationId, $this->changeLog(), $this->records(), $this->schemaReader()->types());
    }

    public function webhooks(): WebhookRepository
    {
        return new WebhookRepository($this->connection(), new SecretBox($this->config()->secret, 'webhooks'));
    }

    /**
     * Deploys, stored and sent as webhooks of kind `deploy`.
     */
    public function deploys(): DeployRepository
    {
        return new DeployRepository($this->webhooks(), new DeliveryRepository($this->connection()), new DeployBuildRepository($this->connection()), $this->connection());
    }

    /**
     * Records what sites' builds report to their deploys, telling
     * webhooks about it.
     */
    public function buildReports(): BuildReports
    {
        return new BuildReports(new DeployBuildRepository($this->connection()), $this->connection(), $this->clock, $this->notifies ? $this->webhookQueue() : null);
    }

    /**
     * The request's webhook queue, one for the whole request, since it
     * remembers the deliveries the request created.
     */
    public function webhookQueue(): WebhookQueue
    {
        return $this->webhookQueue ??= new WebhookQueue($this->webhooks(), new DeliveryRepository($this->connection()), $this->clock);
    }

    public function urlGuard(): UrlGuard
    {
        return new UrlGuard($this->hostResolver);
    }

    /**
     * What operations reach the public internet with, guarded as webhooks
     * are (see `Croon\Extension\PublicHttp`).
     */
    public function publicHttp(): PublicHttp
    {
        return $this->publicHttp ?? new CurlPublicHttp($this->urlGuard());
    }

    public function webhookSender(): WebhookSender
    {
        return new WebhookSender($this->webhooks(), new DeliveryRepository($this->connection()), $this->urlGuard(), $this->webhookTransport, $this->clock);
    }

    /**
     * Whether this request queued emails to send after its response.
     */
    public function queuedMail(): bool
    {
        return $this->outbox !== null && ! $this->outbox->isEmpty();
    }

    /**
     * Work after the response is sent: the emails the request queued, then
     * the scheduled publications that are due (checked at most once a
     * minute), then placeholders of images that have none yet, then webhook
     * deliveries that are due, when this request used the database at all.
     * `$detached` tells whether the response is already finished for the
     * client; where it is not, only requests no site waits on (`$admin`:
     * the admin API and the scheduler's address) do any of the three, one
     * placeholder each, so sites reading the Content API never wait.
     * Emails always go: only the requests that need one queue it.
     */
    public function afterResponse(bool $detached, bool $admin): void
    {
        $this->outbox?->send();

        // Before webhooks, so what a scheduled publication queues goes too;
        // a failure here must not keep them from going.
        if ($this->connection !== null && ($detached || $admin)) {
            try {
                $this->scheduleTrigger()->whenDue();
            } catch (Throwable $exception) {
                (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);
            }
        }

        // Before webhooks too, so a site they rebuild finds the placeholders of new images.
        if ($this->connection !== null && ($detached || $admin)) {
            try {
                $this->placeholders()->makePending($detached ? self::PLACEHOLDER_SECONDS : 0);
            } catch (Throwable $exception) {
                (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);
            }
        }

        if ($this->connection !== null && ($detached || $admin)) {
            $this->webhookSender()->afterResponse($this->webhookQueue?->created() ?? [], $detached, static function (int $seconds): void {
                sleep($seconds);
            });
        }
    }

    public function jobs(): JobRepository
    {
        return new JobRepository($this->connection(), $this->clock);
    }

    public function assets(): AssetRepository
    {
        return new AssetRepository($this->connection());
    }

    /**
     * Chunked uploads in `storage/uploads-tmp/`, never served.
     */
    public function uploads(): ChunkedUploads
    {
        return new ChunkedUploads($this->paths->storage('uploads-tmp'), $this->clock);
    }

    /**
     * Tickets that stand for an actor at the upload endpoint, for one
     * upload each (`uploads.start`).
     */
    public function uploadTickets(): UploadTickets
    {
        return new UploadTickets($this->config()->secret, $this->clock, $this->authenticator());
    }

    public function uploadLimits(): UploadLimits
    {
        return new UploadLimits();
    }

    public function mediaFiles(): MediaFiles
    {
        return new MediaFiles($this->paths->media());
    }

    /**
     * Derived images, with Imagick or GD, whichever this server has.
     */
    public function derivedImages(): DerivedImages
    {
        return new DerivedImages(ImageProcessors::detect(), new ImageLimits(), $this->mediaFiles());
    }

    /**
     * Assets as responses: paths for the panel, or absolute URLs from
     * `$baseUrl` (the installation's) for sites.
     */
    public function assetPresenter(string $baseUrl = ''): AssetPresenter
    {
        return new AssetPresenter($this->derivedImages(), $baseUrl);
    }

    /**
     * Makes images' placeholders after requests, with their work file and
     * lock in `storage/`.
     */
    public function placeholders(): Placeholders
    {
        return new Placeholders($this->assets(), $this->derivedImages(), $this->paths->storage('placeholder'));
    }

    /**
     * The file types the media library takes, AVIF when this server reads it.
     */
    public function fileTypes(): FileTypes
    {
        return new FileTypes(avif: $this->derivedImages()->readsAvif());
    }

    public function assetLibrary(): AssetLibrary
    {
        $derived = $this->derivedImages();
        $types = $this->fileTypes();
        $stripper = new MetadataStripper();

        return new AssetLibrary(
            $this->assets(),
            $this->mediaFiles(),
            $this->uploads(),
            $types,
            $stripper,
            new SvgSanitizer(),
            $this->clock,
            new WorkingCopies($derived, $this->mediaFiles(), $this->uploads(), $types, $stripper),
            $this->connection(),
            keepsSamples: $this->config()->environment === Environment::Development,
        );
    }

    /**
     * The project's settings, with its logo stored in `storage/project/`.
     */
    public function projectSettings(): ProjectSettingsEditor
    {
        return new ProjectSettingsEditor(
            $this->settings(),
            new LogoFiles($this->paths->storage('project'), $this->clock),
        );
    }

    /**
     * The `settings` table: the project's settings and its SEO defaults.
     */
    public function settings(): ProjectSettingsRepository
    {
        return new ProjectSettingsRepository($this->connection(), $this->clock);
    }

    /**
     * Finished backups and the work files of the one being made, in
     * `storage/backups/`, never served.
     */
    public function backupStore(): BackupStore
    {
        return new BackupStore($this->paths->storage('backups'));
    }

    /**
     * Maintenance mode, read on every request before anything else runs.
     */
    public function maintenance(): Maintenance
    {
        return new Maintenance($this->paths->storage('maintenance.json'), $this->paths->storage('update/rollback/rollback.json'), $this->paths->storage('restore/journal.json'));
    }

    public function contentCounter(): ContentCounter
    {
        return new ContentCounter(new LiveSchema(new SchemaFiles($this->paths->schema(), $this->schemaReader()), $this->schemaState()), $this->connection());
    }

    public function backupBuilder(): BackupBuilder
    {
        return new BackupBuilder($this->paths, $this->config(), $this->connection(), $this->jobs(), $this->backupStore(), $this->projectSettings(), $this->contentCounter(), new ErrorLogLogger());
    }

    public function backupVerifier(): BackupVerifier
    {
        return new BackupVerifier($this->jobs(), $this->backupStore(), $this->clock, new ErrorLogLogger());
    }

    /**
     * Restores a backup, in `storage/restore/`, never served.
     */
    public function backupRestorer(): BackupRestorer
    {
        return new BackupRestorer(
            $this->paths,
            $this->config(),
            $this->jobs(),
            $this->backupStore(),
            $this->backupBuilder(),
            $this->backupVerifier(),
            $this->maintenance(),
            new UpdateStore($this->paths->storage('restore')),
            $this->catalogs()->migrations(),
            $this->clock,
            new ErrorLogLogger(),
        );
    }

    /**
     * Whether a request is replacing the installation with a backup right
     * now, told without opening the database it replaces.
     */
    public function isRestoreExchanging(): bool
    {
        return BackupRestorer::isExchanging($this->paths);
    }

    /**
     * Updates in progress and the copies kept for a rollback, in
     * `storage/update/`, never served.
     */
    public function updateStore(): UpdateStore
    {
        return new UpdateStore($this->paths->storage('update'));
    }

    /**
     * Replaces the installation's code with a staged release.
     */
    public function codeSwap(): CodeSwap
    {
        return new CodeSwap($this->paths->root, $this->updateStore(), $this->maintenance());
    }

    /**
     * Verifies releases with the keys in the code and those config.php adds.
     */
    public function releaseSignature(): ReleaseSignature
    {
        return new ReleaseSignature(ReleaseKeys::trusted($this->config()->updates->keys));
    }

    /**
     * The release a complete package carries to install a new server from:
     * the one the feed offers this installation, as the updater would.
     */
    public function packageRelease(): PackageRelease
    {
        return new PackageRelease($this->http, $this->releaseSignature(), $this->config()->updates->feed, $this->proContract(), Application::VERSION);
    }

    public function updateChecker(): UpdateChecker
    {
        return new UpdateChecker($this->http, $this->releaseSignature(), $this->updateStore(), $this->config()->updates->feed, $this->proChecker(), $this->proContract());
    }

    /**
     * The Pro key, kept in `storage/license.json` and activated with the
     * license service config.php names.
     */
    public function proLicense(): ProLicense
    {
        return new ProLicense($this->licenseService(), new LicenseFile($this->paths->storage('license.json')));
    }

    public function licenseService(): LicenseService
    {
        return new LicenseService($this->http, $this->config()->updates->licenses);
    }

    /**
     * `storage/pro-update/`, never served: Pro's last check and the
     * install being prepared, apart from Croon's own updates.
     */
    public function proUpdateStore(): UpdateStore
    {
        return new UpdateStore($this->paths->storage('pro-update'));
    }

    public function proChecker(): ProChecker
    {
        return new ProChecker($this->http, $this->releaseSignature(), $this->proUpdateStore(), $this->licenseService(), $this->proLicense(), Application::VERSION);
    }

    public function proInstaller(): ProInstaller
    {
        return new ProInstaller(
            $this->http,
            $this->releaseSignature(),
            $this->proUpdateStore(),
            new ProLoader($this->paths, $this->releaseSignature(), Application::VERSION),
            $this->paths,
            $this->jobs(),
            new ErrorLogLogger(),
            $this->pro()->version,
        );
    }

    public function updateRequirements(): UpdateRequirements
    {
        return UpdateRequirements::forServer($this->paths->root, $this->updateStore());
    }

    public function releaseInstaller(): ReleaseInstaller
    {
        $store = $this->updateStore();

        return new ReleaseInstaller(
            Application::VERSION,
            $this->http,
            $this->releaseSignature(),
            $store,
            $this->codeSwap(),
            $this->maintenance(),
            $this->updateRequirements(),
            $this->jobs(),
            new Migrator($this->connection(), $this->catalogs()->migrations()),
            $this->paths->storage('migrate.lock'),
            $this->clock,
            new ErrorLogLogger(),
            $this->proChecker(),
            proContract: $this->proContract(),
            mode: $this->config()->updates->mode,
        );
    }

    public function backupDownloads(): BackupDownloads
    {
        return new BackupDownloads($this->backupStore(), $this->operationLog());
    }

    /**
     * Export packages and the work files of the jobs that make and import
     * them, in `storage/packages/`, never served.
     */
    public function packageStore(): PackageStore
    {
        return new PackageStore($this->paths->storage('packages'));
    }

    public function packageDownloads(): PackageDownloads
    {
        return new PackageDownloads($this->packageStore(), $this->operationLog());
    }

    /**
     * Imports packages into this installation, and restores one into an
     * installation being installed from it (`StartingSchema`).
     */
    public function packageImport(): PackageImport
    {
        $types = $this->schemaReader()->types();
        $records = $this->records();
        $check = new RecordCheck($types);
        $assets = $this->assets();
        $files = $this->schemaFiles();
        $content = new ContentImport($records->withOrigin(ChangeOrigin::Import), $this->convertingModels(), $check, $assets, $this->assetLibrary(), new AssetFolderRepository($this->connection()), $this->uploads(), $this->settings(), $this->clock);

        return new PackageImport(
            $this->paths,
            $this->config()->environment,
            $this->jobs(),
            $this->packageStore(),
            $files,
            $this->liveSchema(),
            $this->schemaLock(),
            new PendingChanges($files, $this->schemaState(), $this->schemaLock(), $records, $this->migrationPlanner(), $this->pendingSeeders()),
            $records,
            $check,
            $assets,
            $content,
            $this->projectSettingsPart(),
            $this->projectSettings(),
            $this->peoplePart(),
            $this->secretsPart(),
            new PackageImports($this->connection()),
            $this->startingSchema(),
            $this->clock,
            new ErrorLogLogger(),
        );
    }

    /**
     * The example project that ships with Croon.
     */
    public function exampleProject(): ExampleProject
    {
        return new ExampleProject($this->schemaReader());
    }

    /**
     * Puts the example project into an installation being made.
     */
    public function exampleInstaller(): ExampleInstaller
    {
        $types = $this->schemaReader()->types();
        $project = $this->exampleProject();
        $records = $this->records();
        $unique = new UniqueValues($this->connection(), $records, $types);

        return new ExampleInstaller(
            $project,
            $this->paths,
            $this->schemaFiles(),
            $this->startingSchema(),
            new PendingSeeders($project->seeders(), new SeederLog($this->connection()), $records, new RecordValidity($types), new RecordValues($types), $unique, $this->assets(), $this->fileTypes(), $this->settings()),
            new SeederRunner($project->seeders(), $records->withOrigin(ChangeOrigin::Seed), $unique, $this->assets(), $this->assetLibrary(), $this->assetFolders(), $this->uploads(), $this->settings()),
            $this->assets(),
            $this->assetLibrary(),
            $this->assetFolders(),
            $this->uploads(),
            $this->mediaFiles(),
            $this->settings(),
            $this->projectSettings(),
            $this->schedules(),
            $this->clock,
            new Randomizer(),
        );
    }

    /**
     * Changes the schema files and the applied schema, under the schema lock.
     */
    public function schemaEditor(): SchemaEditor
    {
        return new SchemaEditor($this->schemaFiles(), $this->schemaState(), $this->config()->schemaEditing, $this->schemaLock(), $this->convertingModels(), $this->notifies ? $this->webhookQueue() : null);
    }

    /**
     * The operations engine. `$baseUrl` is the installation's address as the
     * request reached it, so the asset URLs operations serve as the Content
     * API does (`contentApi.query`) are the same absolute ones.
     */
    public function engine(string $baseUrl): Engine
    {
        return new Engine($this->catalog($baseUrl), $this->connection(), $this->operationLog(), $this->clock, $this->destructiveGate(), $this->publicHttp(), $this->servicesFor(...));
    }

    /**
     * What stands between agents and destructive operations, by the
     * environment this installation runs in.
     */
    public function destructiveGate(): DestructiveGate
    {
        return new DestructiveGate(
            new ConfirmationCodes($this->config()->secret),
            new ConfirmationGrants($this->connection()),
            $this->config()->environment,
        );
    }

    /**
     * The MCP server for agents, an adapter over the same engine and
     * catalog the admin API uses.
     */
    public function mcpServer(string $baseUrl): McpServer
    {
        $catalog = $this->catalog($baseUrl);

        $gate = $this->destructiveGate();

        return new McpServer(
            $catalog,
            new Engine($catalog, $this->connection(), $this->operationLog(), $this->clock, $gate, $this->publicHttp(), $this->servicesFor(...)),
            $gate,
            $this->clock,
            $this->config()->environment,
            $this->maintenance()->reason($this->clock->now()),
        );
    }

    /**
     * Every operation of the admin API, `operations.describe` included,
     * which describes the others.
     */
    public function catalog(string $baseUrl): Catalog
    {
        $tokens = $this->tokens();
        $reader = $this->schemaReader();
        $files = new SchemaFiles($this->paths->schema(), $reader);
        $state = $this->schemaState();
        $live = new LiveSchema($files, $state);
        $jobs = $this->jobs();
        $converting = new ConvertingModels($jobs, new MigrationLog($this->connection()));
        $lock = $this->schemaLock();
        $editor = $this->schemaEditor();
        $types = $reader->types();
        $records = $this->records();
        $unique = new UniqueValues($this->connection(), $records, $types);
        $values = new RecordValues($types);
        $actors = new ActorNames($this->connection());
        $assets = $this->assets();
        $content = [$live, $records, $values, $types, $unique, $converting, $actors, $assets, $this->catalogs()->recordWriteRules()];
        $uploadedValues = new UploadedValues($this->uploads());
        $revisions = $this->revisions();
        $schedules = $this->schedules();
        $schedulePresenter = new SchedulePresenter($schedules, $actors);
        $assetUsage = new AssetUsage($records, $types, $this->settings());
        $media = [$assets, $this->assetLibrary(), $this->uploads(), $this->assetPresenter(), $assetUsage, $live, $this->assetFolders()];
        $seo = new SeoDefaultsEditor($this->settings(), $assets);
        $planner = new ConversionPlanner($types, $this->catalogs()->converters());
        $migrationFiles = new MigrationFiles($this->paths->schema());
        $migrationLog = new MigrationLog($this->connection());
        $migrationWriter = new MigrationWriter($migrationFiles, $migrationLog, $this->config()->environment, $this->clock);
        $migrations = $this->migrationPlanner();
        $recordConversion = new RecordConversion($records, $jobs, $types->validations(), $types);
        $recordDeletion = new RecordDeletion($records);
        $conversions = new FieldConversionJob($files, $state, $editor, $planner, $records, $jobs, $recordConversion, $migrationWriter, $converting, $types);
        $modelDeletion = new ModelDeletionJob($files, $state, $editor, $records, $recordDeletion, $jobs, $types, $migrationWriter, $converting);
        $exampleRemoval = new ExampleRemoval($this->exampleProject(), $files, $state, $editor, $types, $records, $converting, $migrationWriter, $assets, $this->assetLibrary(), $assetUsage, $this->projectSettings());
        $seederFiles = new SeederFiles($this->paths->schema());
        $seederLog = new SeederLog($this->connection());
        $seeders = $this->pendingSeeders();
        $seeding = new SeederRunner($seederFiles, $records->withOrigin(ChangeOrigin::Seed), $unique, $assets, $this->assetLibrary(), $this->assetFolders(), $this->uploads(), $this->settings());
        $pending = new PendingChanges($files, $state, $lock, $records, $migrations, $seeders);
        $history = new SchemaApplications($this->connection());
        $preferences = new PersonalPreferences($this->preferences(), $live, $types);
        $project = $this->projectSettings();
        $roles = $this->roles();
        $people = $this->userAdministration();
        $roleAdministration = $this->roleAdministration();
        $account = new PersonalAccount($this->users(), $this->sessions(), $this->userLinks(), $this->loginThrottle());
        $backups = $this->backupStore();
        $backupBuilder = $this->backupBuilder();
        $backupVerifier = $this->backupVerifier();
        $backupRestorer = $this->backupRestorer();
        $applying = new SchemaApplyJob($files, $state, $editor, $pending, $records, new RecordValidity($types), $unique, $jobs, $backups, $backupBuilder, $backupVerifier, $history, $migrations, $migrationLog, $recordConversion, $recordDeletion, $seeders, $seeding, $seederLog, $seederFiles, $this->config()->environment, $this->clock);
        $handlers = new JobHandlers([$conversions, $modelDeletion, $applying]);
        $packages = $this->packageStore();
        $packageBuilder = new PackageBuilder($this->paths, $this->config(), $jobs, $packages, $live, $records, $assets, new AssetFolderRepository($this->connection()), $this->mediaFiles(), $project, $this->projectSettingsPart(), $this->peoplePart(), $this->secretsPart(), $this->packageRelease(), new ErrorLogLogger());
        $packageImport = $this->packageImport();
        $updateChecker = $this->updateChecker();
        $releaseInstaller = $this->releaseInstaller();
        $proLicense = $this->proLicense();
        $proChecker = $this->proChecker();
        $proInstaller = $this->proInstaller();
        $proStatus = new GetProStatus($proChecker, $proInstaller, $jobs, $this->pro());
        $host = self::host($baseUrl);
        $updateStatus = new GetUpdateStatus(
            Application::VERSION,
            $this->config()->updates->feed,
            ReleaseKeys::trusted($this->config()->updates->keys),
            $updateChecker,
            $this->updateRequirements(),
            $this->updateStore(),
            $jobs,
            $this->maintenance(),
            $this->pro(),
            $proStatus,
            $this->config()->updates->mode,
            $this->codeSwap()->isRepository(),
        );

        $catalog = new Catalog([
            new GetCurrentActor(),
            new GetPreferences($preferences),
            new UpdatePreferences($preferences),
            new UpdateProfile($account),
            new ChangePassword($account),
            new ListUsers($people),
            new DeleteUser($people),
            new ListRoles($roleAdministration, $live, $this->signInLimit()),
            new GetProjectSettings($project, $this->uploadLimits(), $this->derivedImages()->maxPixels()),
            new UpdateProjectSettings($project),
            new UploadProjectLogo($project),
            new DeleteProjectLogo($project),
            new UpdateProjectNote($project),
            new GetSeoDefaults($seo, $this->config()->environment),
            new UpdateSeoDefaults($seo, $live, $this->config()->environment),
            new ListTokens($tokens),
            new CreateToken($tokens, $roles, $live, $this->signInLimit()),
            new RevokeToken($tokens, $roles, $live),
            new ListOperations($this->operationLog(), $records),
            new PrepareConnection($this->oauthClients(), $baseUrl, $baseUrl . Routes::MCP),
            new AuthorizeConnection($this->oauthClients(), $baseUrl, $baseUrl . Routes::MCP, $this->authorizationCodes(), $roles, $live, $this->signInLimit()),
            new ListConnections($this->agentConnections(), $this->users()),
            new RevokeConnection($this->agentConnections()),
            new GetSchema($live, $converting, $types, $this->catalogs()->modelKinds()),
            new GetSchemaTypes($live, new SiteTypes($this->schemaReader()->types())),
            new GetSchemaStatus($files, $state, $this->config()->environment, $this->config()->schemaEditing, $seeders),
            new ListSchemaChanges($pending),
            new ApplySchema($applying),
            new ListSchemaHistory($history),
            new ListSamples($live, $records, $assets, $assetUsage, $this->config()->environment, $types),
            new GenerateSamples(...$content, environment: $this->config()->environment, clock: $this->clock, random: new Randomizer(), images: new SampleImages($this->assetLibrary(), $this->uploads(), $this->mediaFiles(), $this->settings())),
            new DeleteSamples(...$content, library: $this->assetLibrary(), usage: $assetUsage),
            new KeepSamples(...$content),
            new KeepAllSamples(...$content),
            new GetExample($exampleRemoval, $this->config()->schemaEditing),
            new RemoveExample($exampleRemoval),
            new MarkSeeder($this->seederWriter(), $records, $live),
            new UnmarkSeeder($this->seederWriter(), $records, $live),
            new CreateModel($editor, $reader, $this->catalogs()->modelKinds()),
            new UpdateModel($editor, $reader, $records),
            new DeleteModel($editor, $reader, $files, $records, $modelDeletion, $migrationWriter),
            new CreateField($editor, $reader),
            new UpdateField($editor, $reader, $records, $unique, $migrationWriter),
            new DeleteField($editor, $reader, $files),
            new ReorderFields($editor, $reader),
            new ReorderModels($editor, $reader),
            new ListConversions($files, $planner),
            new ConvertField($conversions),
            new UpdateLocales($editor, $reader, $files, $converting, $records),
            new CheckLocale($live, new MissingTranslations($records, $values)),
            new GetNavigation($live),
            new UpdateNavigation($editor, $reader, $roles),
            new ListRecords(...$content, assetPresenter: $this->assetPresenter(), schedulePresenter: $schedulePresenter, seeders: $seederFiles),
            new GetRecord(...$content, seeders: $seederFiles, schedulePresenter: $schedulePresenter),
            new ListRecordLinks(...$content),
            new CreateRecord(...$content, environment: $this->config()->environment, uploaded: $uploadedValues),
            new UpdateRecord(...$content, uploaded: $uploadedValues),
            new PatchRecord(...$content),
            new DuplicateRecord(...$content, copy: new RecordCopy($types, $unique)),
            new MoveRecord(...$content),
            new AddRecordLocale(...$content),
            new RemoveRecordLocale(...$content),
            new ListPendingRecords($live, new PendingRecords($this->connection()), $actors),
            new PublishRecord(...$content),
            new PublishRecords(...$content),
            new UnpublishRecord(...$content),
            new DeleteRecord(...$content),
            new ListRevisions(...$content, revisions: $revisions),
            new GetRevision(...$content, revisions: $revisions),
            new RestoreRevision(...$content, revisions: $revisions),
            new ScheduleRecord(...$content, schedules: $schedules, schedulePresenter: $schedulePresenter),
            new UnscheduleRecord(...$content, schedules: $schedules, schedulePresenter: $schedulePresenter),
            new ListScheduledRecords($live, $records, $schedules, $actors),
            new GetScheduler($this->config()->secret, $this->scheduleTrigger(), $schedules),
            new ListAssets(...$media),
            new GetAsset(...$media),
            new ListAssetUsage(...$media),
            new StartUpload($this->uploads(), $this->uploadLimits(), $this->settings(), $this->uploadTickets(), $baseUrl),
            new CreateAsset(...$media, environment: $this->config()->environment),
            new CreateAssetFromUrl(...$media, remote: new RemoteFiles($this->uploads(), $this->urlGuard(), $this->downloader), settings: $this->settings(), environment: $this->config()->environment),
            new UpdateAsset(...$media),
            new ReplaceAsset(...$media),
            new DeleteAsset(...$media),
            new MoveAssets(...$media),
            new ListAssetFolders(...$media),
            new CreateAssetFolder(...$media),
            new RenameAssetFolder(...$media),
            new MoveAssetFolder(...$media),
            new DeleteAssetFolder(...$media),
            new GetDashboard($live, new ContentSummary($this->connection(), $records, $actors, new RecordPresenter($types)), $this->pro()),
            new QueryContent($live, $types, $this->contentReader($baseUrl)),
            new ListContentTokens($this->contentTokens()),
            new CreateContentToken($this->contentTokens()),
            new RevokeContentToken($this->contentTokens()),
            new ListJobs($jobs, $handlers),
            new GetJob($jobs, $handlers),
            new RunJob($jobs, $handlers, $this->operationLog()),
            new ConfirmJob($jobs, $handlers, $files),
            new CancelJob($jobs, $handlers),
            new ListBackups($backups, $jobs, $project, $this->contentCounter()),
            new CreateBackup($backupBuilder),
            new RunBackup($jobs, $backupBuilder, $backupVerifier, $backupRestorer, $this->operationLog()),
            new CancelBackup($jobs, $backups, $backupRestorer),
            new VerifyBackup($backupVerifier),
            new DeleteBackup($backups, $jobs),
            new UploadBackup($this->uploads(), $backups, $this->config()->installationId),
            new RestoreBackup($backupRestorer, $this->mailSettings()),
            new ListPackages($packages, $jobs, $project, $this->config()->updates->feed),
            new CreatePackage($packageBuilder, $this->packageRelease()),
            new UploadPackage($this->uploads(), $packages),
            new InspectPackage($packages, $packageImport),
            new ImportPackage($jobs, $packages, $packageImport),
            new RunPackage($jobs, $packageBuilder, $packageImport, $packages, $this->operationLog()),
            new CancelPackage($jobs, $packages),
            new DeletePackage($packages, $jobs),
            ...$this->deployOperations(),
            ...$this->webhookOperations($live),
            new GetSyncSettings(new SyncSettings($this->connection(), $this->clock)),
            new UpdateSyncSettings(new SyncSettings($this->connection(), $this->clock)),
            new GetPreviewSettings($this->previewSettings()),
            new UpdatePreviewSettings($this->previewSettings()),
            new CreatePreviewLink($live, $this->records(), $types, $this->previewSettings(), $this->previewCredentials()),
            new GetMailSettings($this->mailSettings(), $this->settings()),
            new UpdateMailSettings($this->mailSettings(), $this->settings()),
            new SendTestEmail($this->mailSettings(), $this->settings(), $this->users(), $this->preferences(), $this->mailer),
            $updateStatus,
            new CheckForUpdates($updateChecker, $updateStatus, $proLicense, $proChecker, $proStatus),
            new GetLicense($proLicense),
            new ActivateLicense($proLicense, $host, $proChecker),
            new RemoveLicense($proLicense, $proChecker),
            $proStatus,
            new CheckPro($proLicense, $proChecker, $proStatus),
            new InstallPro($proChecker, $proInstaller, $this->pro()),
            new RunProInstall($jobs, $proInstaller, $this->operationLog()),
            new CancelProInstall($jobs, $proInstaller),
            new StartUpdate($updateChecker, $releaseInstaller),
            new UploadUpdate($this->uploads(), $releaseInstaller),
            new RunUpdate($jobs, $releaseInstaller, $this->operationLog()),
            new ConfirmUpdate($jobs, $releaseInstaller),
            new CancelUpdate($jobs, $releaseInstaller),
            ...$this->catalogs()->operations(),
        ]);

        return $catalog->with(new DescribeOperations($catalog));
    }

    /**
     * @return list<Operation>
     */
    private function deployOperations(): array
    {
        $dependencies = [$this->deploys(), $this->webhookQueue(), $this->urlGuard(), $this->config()->secret];

        return [
            new ListDeploys(...$dependencies),
            new GetDeployStatus(...$dependencies),
            new CreateDeploy(...$dependencies),
            new UpdateDeploy(...$dependencies),
            new DeleteDeploy(...$dependencies),
            new RunDeploy(...$dependencies),
        ];
    }

    /**
     * @return list<Operation>
     */
    private function webhookOperations(LiveSchema $schema): array
    {
        $dependencies = [$this->webhooks(), new DeliveryRepository($this->connection()), $this->webhookQueue(), $this->urlGuard(), $schema];

        return [
            new ListWebhooks(...$dependencies),
            new CreateWebhook(...$dependencies),
            new UpdateWebhook(...$dependencies),
            new DeleteWebhook(...$dependencies),
            new TestWebhook(...$dependencies),
            new RedeliverWebhook(...$dependencies),
            new ListDeliveries(...$dependencies),
            new MoveWebhookToDeploys($this->webhooks(), $this->deploys()),
        ];
    }

    private function configFile(): ConfigFile
    {
        return new ConfigFile($this->paths->config(), $this->paths->storage());
    }

    private function convertingModels(): ConvertingModels
    {
        return new ConvertingModels($this->jobs(), new MigrationLog($this->connection()));
    }

    private function migrationPlanner(): MigrationPlanner
    {
        $types = $this->schemaReader()->types();

        return new MigrationPlanner(new MigrationFiles($this->paths->schema()), new MigrationLog($this->connection()), new ConversionPlanner($types, $this->catalogs()->converters()), $types, $this->records());
    }

    private function pendingSeeders(): PendingSeeders
    {
        $types = $this->schemaReader()->types();
        $records = $this->records();

        return new PendingSeeders(
            new SeederFiles($this->paths->schema()),
            new SeederLog($this->connection()),
            $records,
            new RecordValidity($types),
            new RecordValues($types),
            new UniqueValues($this->connection(), $records, $types),
            $this->assets(),
            $this->fileTypes(),
            $this->settings(),
        );
    }

    /**
     * Applies the schema files of an installation that starts with them
     * (a package restored, the example project) as its starting schema.
     */
    private function startingSchema(): StartingSchema
    {
        return new StartingSchema(
            $this->schemaFiles(),
            $this->schemaEditor(),
            new MigrationFiles($this->paths->schema()),
            new MigrationLog($this->connection()),
            new SeederFiles($this->paths->schema()),
            new SeederLog($this->connection()),
            new SchemaApplications($this->connection()),
            $this->config()->environment,
            $this->clock,
        );
    }

    private function projectSettingsPart(): ProjectSettingsPart
    {
        return new ProjectSettingsPart($this->projectSettings(), $this->settings(), new SyncSettings($this->connection(), $this->clock), $this->previewSettings());
    }

    private function peoplePart(): PeoplePart
    {
        return new PeoplePart(new TableRows($this->connection()));
    }

    private function secretsPart(): SecretsPart
    {
        return new SecretsPart($this->webhooks(), $this->mailSettings(), new TableRows($this->connection()));
    }

    /**
     * The host of an admin API base URL, lowercase, or null where there is
     * none (outside a web request).
     */
    private static function host(string $baseUrl): ?string
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}

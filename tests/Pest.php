<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\Authenticator;
use Croon\Container;
use Croon\Extension\Extension;
use Croon\Extension\LoadedPackage;
use Croon\Paths;
use Croon\Tests\Support\TeamPackage;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\PasswordHasher;
use Croon\Users\Role;
use Croon\Users\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const TEST_PASSWORD = 'correct horse battery';

/**
 * bcrypt's lowest cost: at PHP's default cost, hashing and checking the
 * passwords of the people each test signs in would take most of the run.
 */
const TEST_PASSWORD_COST = 4;

pest()->afterEach(function (): void {
    TemporaryInstallation::cleanUp();
    testPackages([]);
    testTeam(true);
})->in('Feature', 'Unit');

/**
 * The packages the Croon under test loads besides the core, as Pro or an
 * extension would be; none unless a test sets them (and then until it
 * ends). Setting them again between requests is how a test takes a
 * package away. A plain `Extension` loads as Pro would (its field types
 * come from `pro`); a `LoadedPackage` names where they come from, as an
 * extension's name.
 *
 * @param  list<Extension|LoadedPackage>|null  $packages  the packages from now on
 * @return list<LoadedPackage>
 */
function testPackages(?array $packages = null): array
{
    /** @var list<LoadedPackage> $current */
    static $current = [];

    if ($packages !== null) {
        $current = array_map(static fn(Extension|LoadedPackage $package): LoadedPackage => $package instanceof LoadedPackage ? $package : new LoadedPackage(LoadedPackage::PRO, $package), $packages);
    }

    return $current;
}

/**
 * Whether the Croon under test lets several people sign in, as Pro does
 * (`TeamPackage`): yes unless a test says otherwise (and then until it
 * ends), since most tests sign in people of several roles. Tests of
 * Community's one person (`SignInLimit`) turn it off.
 */
function testTeam(?bool $allowed = null): bool
{
    /** @var bool $current */
    static $current = true;

    if ($allowed !== null) {
        $current = $allowed;
    }

    return $current;
}

/**
 * Sends a request through a Croon application installed at `$root`
 * (by default, a folder that does not exist: a fresh, empty upload).
 *
 * @param  array<string, string>  $server  `HTTP_*` keys set request headers
 * @param  array<string, string>  $cookies
 */
function request(
    string $method,
    string $uri,
    ?string $root = null,
    array $server = [],
    ?string $json = null,
    array $cookies = [],
): Response {
    $request = Request::create($uri, $method, cookies: $cookies, server: $server, content: $json);

    if ($json !== null) {
        $request->headers->set('Content-Type', 'application/json');
    }

    return (new Application(testContainer(new Paths($root ?? sys_get_temp_dir() . '/croon-missing'))))->handle($request);
}

/**
 * The services of the installation at `$paths`, hashing passwords at the
 * test cost.
 */
function testContainer(Paths $paths): Container
{
    return new Container($paths, passwords: new PasswordHasher(TEST_PASSWORD_COST), packages: testContainerPackages());
}

/**
 * What the Croon under test loads: the test's packages (`testPackages()`),
 * and a team unless the test turned it off (`testTeam()`).
 *
 * @return list<LoadedPackage>
 */
function testContainerPackages(): array
{
    return [...testPackages(), ...(testTeam() ? [new LoadedPackage(LoadedPackage::PRO, new TeamPackage())] : [])];
}

/**
 * The version of the draft of record `$id` at `$paths`, which changes to it
 * send as `version` (see `RecordOperation::assertCurrent()`). `$id` may be
 * read from a response, so it is checked to be an ID.
 */
function versionOf(Paths $paths, mixed $id): int
{
    if (! is_string($id)) {
        throw new LogicException('A record ID is a string.');
    }

    return (testContainer($paths)->records()->find($id) ?? throw new LogicException(sprintf('Record "%s" does not exist.', $id)))->version;
}

/**
 * Decoded JSON body of a response.
 *
 * @return array<mixed>
 */
function body(Response $response): array
{
    $body = json_decode((string) $response->getContent(), true);

    return is_array($body) ? $body : [];
}

/**
 * Value at a dot path of a JSON response body, such as `tokens.0.id`, or
 * null when the path does not exist.
 */
function json(Response $response, string $path): mixed
{
    $value = body($response);

    foreach (explode('.', $path) as $segment) {
        if (! is_array($value) || ! array_key_exists($segment, $value)) {
            return null;
        }

        $value = $value[$segment];
    }

    return $value;
}

/**
 * Text at a dot path of a JSON response body, failing the test when the
 * path holds anything else.
 */
function jsonText(Response $response, string $path): string
{
    $value = json($response, $path);

    return is_string($value) ? $value : throw new LogicException("No text at {$path}: " . $response->getContent());
}

/**
 * Creates an active user in an installed temporary installation, with a
 * built-in role or the ID of a custom one.
 */
function createUser(Paths $paths, Role|string $role, string $email = 'ada@example.com'): User
{
    $users = testContainer($paths)->users();
    $role = $role instanceof Role ? $role->value : $role;
    $users->create('Test ' . ucfirst($role), $email, TEST_PASSWORD, $role);

    return $users->findByCredentials($email, TEST_PASSWORD) ?? throw new LogicException('User was not created.');
}

/**
 * Signs in through the API and returns the session cookie value.
 */
function signIn(Paths $paths, string $email = 'ada@example.com'): string
{
    $response = request('POST', '/api/auth/login', $paths->root, json: json_encode(
        ['email' => $email, 'password' => TEST_PASSWORD],
        JSON_THROW_ON_ERROR,
    ));

    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === Authenticator::SESSION_COOKIE) {
            return (string) $cookie->getValue();
        }
    }

    throw new LogicException('Sign-in returned no session cookie: ' . $response->getContent());
}

/**
 * Runs an admin API operation as the actor behind `$credentials`: a session
 * cookie value, or an API token secret (`cr_...`).
 *
 * @param  array<string, mixed>  $input
 */
function operation(Paths $paths, string $credentials, string $name, array $input = []): Response
{
    $isToken = str_starts_with($credentials, ApiTokenRepository::SECRET_PREFIX);

    return request(
        'POST',
        '/api/admin/' . $name,
        $paths->root,
        server: $isToken ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $credentials] : [],
        json: json_encode((object) $input, JSON_THROW_ON_ERROR),
        cookies: $isToken ? [] : [Authenticator::SESSION_COOKIE => $credentials],
    );
}

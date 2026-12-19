<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Container;
use Croon\Mail\MailSettings;
use Croon\Mail\MailSettingsRepository;
use Croon\Mail\MailTransport;
use Croon\Mail\SmtpEncryption;
use Croon\Paths;
use Croon\Support\SecretBox;
use Croon\Tests\Support\FakeMailer;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\PasswordHasher;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a request through an application whose email goes to `$mailer`,
 * and does the work after the response, as `index.php` does.
 *
 * @param  array<string, string>  $server
 * @param  array<string, string>  $cookies
 */
function mailRequest(Paths $paths, FakeMailer $mailer, string $method, string $uri, ?string $json = null, array $server = [], array $cookies = []): Response
{
    $application = new Application(new Container($paths, passwords: new PasswordHasher(TEST_PASSWORD_COST), mailer: $mailer, packages: testContainerPackages()));
    $request = Request::create($uri, $method, cookies: $cookies, server: $server, content: $json);
    $request->headers->set('Content-Type', 'application/json');
    $response = $application->handle($request);
    $application->terminate($request);

    return $response;
}

/**
 * Runs an admin operation as `$session` with email going to `$mailer`.
 *
 * @param  array<string, mixed>  $input
 */
function mailOperation(Paths $paths, FakeMailer $mailer, string $session, string $name, array $input = []): Response
{
    return mailRequest($paths, $mailer, 'POST', '/api/admin/' . $name, json_encode((object) $input, JSON_THROW_ON_ERROR), cookies: [Authenticator::SESSION_COOKIE => $session]);
}

/**
 * Asks for a password reset email for `$email`.
 *
 * @param  array<string, string>  $server
 */
function requestReset(Paths $paths, FakeMailer $mailer, string $email, string $uri = '/api/auth/password-reset', array $server = [], ?string $locale = null): Response
{
    return mailRequest($paths, $mailer, 'POST', $uri, json_encode(['email' => $email] + ($locale === null ? [] : ['locale' => $locale]), JSON_THROW_ON_ERROR), $server);
}

/**
 * An installed installation with an admin, whose emails link to
 * `https://cms.example.com/site`, as the installer would have recorded.
 */
function mailInstallation(MailTransport $transport = MailTransport::Php): Paths
{
    $paths = TemporaryInstallation::create(installed: true);
    $admin = createUser($paths, Role::Admin);
    testContainer($paths)->mailSettings()->save(new MailSettings(), new MailSettings($transport, panelUrl: 'https://cms.example.com/site'), $admin->id);

    return $paths;
}

/**
 * The settings `mail.update` takes, with `$changes`.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function mailInput(array $changes = []): array
{
    return $changes + [
        'transport' => 'smtp',
        'fromAddress' => 'web@example.com',
        'fromName' => 'Acme web',
        'panelUrl' => 'https://cms.example.com/site/',
        'smtpHost' => 'smtp.example.com',
        'smtpPort' => 465,
        'smtpEncryption' => 'tls',
        'smtpUsername' => 'web@example.com',
        'smtpPassword' => 'mailbox password',
    ];
}

describe('mail settings', function (): void {
    it('start with the server\'s mail function and no panel address', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $settings = testContainer($paths)->mailSettings()->get();

        expect($settings->toArray())->toBe([
            'transport' => 'php',
            'fromAddress' => '',
            'fromName' => '',
            'panelUrl' => null,
            'smtpHost' => '',
            'smtpPort' => 587,
            'smtpEncryption' => 'auto',
            'smtpUsername' => '',
            'smtpPasswordSet' => false,
            'smtpPasswordUnreadable' => false,
        ])
            ->and($settings->resetAvailable())->toBeFalse()
            ->and($settings->senderAddress())->toBeNull();
    });

    it('keep what is saved, with the password encrypted', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $repository = testContainer($paths)->mailSettings();
        $after = new MailSettings(MailTransport::Smtp, 'web@example.com', 'Acme', 'https://cms.example.com', 'smtp.example.com', 465, SmtpEncryption::Tls, 'web');
        $repository->save($repository->get(), $after, 'admin');
        $repository->savePassword('mailbox password', 'admin');
        $stored = testContainer($paths)->connection()->fetchValue("SELECT value FROM croon_settings WHERE name = 'mail.smtpPassword'");
        $settings = $repository->get();

        expect($settings->toArray())->toMatchArray(['transport' => 'smtp', 'smtpHost' => 'smtp.example.com', 'smtpPort' => 465, 'smtpEncryption' => 'tls', 'smtpPasswordSet' => true, 'smtpPasswordUnreadable' => false])
            ->and($settings->smtpPassword)->toBe('mailbox password')
            ->and($stored)->toBeString()
            ->and(is_string($stored) ? $stored : '')->not->toContain('mailbox password')
            ->and($settings->senderAddress())->toBe('web@example.com');

        $repository->savePassword(null, 'admin');

        expect($repository->get()->smtpPasswordSet)->toBeFalse();
    });

    it('cannot read the password beside another server, as in a backup edited before it was restored', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $container = testContainer($paths);
        $repository = $container->mailSettings();
        $repository->save($repository->get(), new MailSettings(MailTransport::Smtp, smtpHost: 'smtp.example.com', smtpUsername: 'web'), 'admin');
        $repository->savePassword('mailbox password', 'admin');

        $container->connection()->execute("UPDATE croon_settings SET value = '\"smtp.elsewhere.example\"' WHERE name = 'mail.smtpHost'");
        $moved = $repository->get();
        $container->connection()->execute("UPDATE croon_settings SET value = '\"smtp.example.com\"' WHERE name = 'mail.smtpHost'");

        expect($moved->smtpHost)->toBe('smtp.elsewhere.example')
            ->and($moved->smtpPassword)->toBeNull()
            ->and($moved->smtpPasswordUnreadable())->toBeTrue()
            ->and($repository->get()->smtpPassword)->toBe('mailbox password');
    });

    it('bind a password saved before passwords were bound, once, and read no unbound one after that', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $container = testContainer($paths);
        $repository = $container->mailSettings();
        $repository->save($repository->get(), new MailSettings(MailTransport::Smtp, smtpHost: 'smtp.example.com'), 'admin');
        $unbound = json_encode((new SecretBox($container->config()->secret, 'settings'))->encrypt('mailbox password', 'settings/mail.smtpPassword'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $store = static fn(): int => $container->connection()->execute(
            "INSERT INTO croon_settings (name, value, updated_by, updated_at) VALUES ('mail.smtpPassword', :value, 'admin', '2026-11-20 12:00:00')",
            ['value' => $unbound],
        );
        $stored = static fn(): mixed => $container->connection()->fetchValue("SELECT value FROM croon_settings WHERE name = 'mail.smtpPassword'");
        // An installation updated from a release that did not bind passwords.
        @unlink($paths->storage(MailSettingsRepository::BOUND_MARKER));
        $store();

        expect($repository->get()->smtpPassword)->toBe('mailbox password')
            ->and($stored())->not->toBe($unbound)
            ->and(is_file($paths->storage(MailSettingsRepository::BOUND_MARKER)))->toBeTrue()
            ->and($repository->get()->smtpPassword)->toBe('mailbox password');

        // A backup from before brings the unbound password back, beside any server.
        $container->connection()->execute("DELETE FROM croon_settings WHERE name = 'mail.smtpPassword'");
        $store();

        expect($repository->get()->smtpPassword)->toBeNull()
            ->and($repository->get()->smtpPasswordUnreadable())->toBeTrue()
            ->and($stored())->toBe($unbound);
    });

    it('keep a password from before readable when the change that first read it is undone', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $container = testContainer($paths);
        $repository = $container->mailSettings();
        $container->connection()->execute(
            "INSERT INTO croon_settings (name, value, updated_by, updated_at) VALUES ('mail.smtpPassword', :value, 'admin', '2026-11-20 12:00:00')",
            ['value' => json_encode((new SecretBox($container->config()->secret, 'settings'))->encrypt('mailbox password', 'settings/mail.smtpPassword'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
        );
        @unlink($paths->storage(MailSettingsRepository::BOUND_MARKER));

        try {
            $container->connection()->transaction(function () use ($repository): never {
                $repository->get();

                throw new RuntimeException('refused');
            });
        } catch (RuntimeException) {
            // The transaction is undone, and the password with it stays as it was stored.
        }

        expect(is_file($paths->storage(MailSettingsRepository::BOUND_MARKER)))->toBeFalse()
            ->and($repository->get()->smtpPassword)->toBe('mailbox password')
            ->and(is_file($paths->storage(MailSettingsRepository::BOUND_MARKER)))->toBeTrue();
    });

    it('tell when the password was encrypted by another installation', function (): void {
        $paths = TemporaryInstallation::create(installed: true);
        $container = testContainer($paths);
        $elsewhere = new SecretBox(str_repeat('b', 64), 'settings');
        $container->connection()->execute(
            "INSERT INTO croon_settings (name, value, updated_by, updated_at) VALUES ('mail.smtpPassword', :value, 'admin', '2026-11-20 12:00:00')",
            ['value' => json_encode($elsewhere->encrypt('secret', 'settings/mail.smtpPassword'), JSON_THROW_ON_ERROR)],
        );
        $settings = $container->mailSettings()->get();

        expect($settings->smtpPassword)->toBeNull()
            ->and($settings->toArray())->toMatchArray(['smtpPasswordSet' => true, 'smtpPasswordUnreadable' => true]);
    });
});

describe('mail operations', function (): void {
    it('let only admins read and change the settings', function (): void {
        $paths = mailInstallation();
        createUser($paths, Role::Developer, 'dev@example.com');
        $mailer = new FakeMailer();
        $admin = signIn($paths);
        $developer = signIn($paths, 'dev@example.com');

        expect(mailOperation($paths, $mailer, $developer, 'mail.get')->getStatusCode())->toBe(403)
            ->and(mailOperation($paths, $mailer, $developer, 'mail.update', mailInput())->getStatusCode())->toBe(403)
            ->and(mailOperation($paths, $mailer, $developer, 'mail.test')->getStatusCode())->toBe(403)
            ->and(body(mailOperation($paths, $mailer, $admin, 'mail.get')))->toBe([
                'mail' => (new MailSettings(panelUrl: 'https://cms.example.com/site'))->toArray(),
                'defaults' => ['fromAddress' => 'noreply@cms.example.com', 'fromName' => 'Croon'],
                'passwordReset' => true,
            ]);
    });

    it('save the settings without ever showing or logging the password', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        $admin = signIn($paths);

        $response = mailOperation($paths, $mailer, $admin, 'mail.update', mailInput());
        $log = testContainer($paths)->connection()->fetchValue("SELECT input FROM croon_operation_log WHERE operation = 'mail.update'");

        expect($response->getStatusCode())->toBe(200)
            ->and(json($response, 'mail'))->toMatchArray([
                'transport' => 'smtp',
                'panelUrl' => 'https://cms.example.com/site',
                'smtpPasswordSet' => true,
            ])
            ->and((string) $response->getContent())->not->toContain('mailbox password')
            ->and($log)->toBeString()
            ->and(is_string($log) ? $log : '')->not->toContain('mailbox password')
            ->and(testContainer($paths)->mailSettings()->get()->smtpPassword)->toBe('mailbox password');

        // Leaving the password out keeps it; clearing it removes it.
        mailOperation($paths, $mailer, $admin, 'mail.update', mailInput(['smtpPassword' => '', 'fromName' => 'Example']));

        expect(testContainer($paths)->mailSettings()->get()->smtpPassword)->toBe('mailbox password');

        mailOperation($paths, $mailer, $admin, 'mail.update', mailInput(['smtpPassword' => '', 'clearSmtpPassword' => true]));

        expect(testContainer($paths)->mailSettings()->get()->smtpPasswordSet)->toBeFalse();
    });

    it('keep a saved password only for the server it was saved for', function (array $change): void {
        /** @var array<string, mixed> $change */
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        $admin = signIn($paths);
        mailOperation($paths, $mailer, $admin, 'mail.update', mailInput());

        $refused = mailOperation($paths, $mailer, $admin, 'mail.update', mailInput(['smtpPassword' => ''] + $change));
        $settings = testContainer($paths)->mailSettings()->get();

        expect($refused->getStatusCode())->toBe(422)
            ->and(json($refused, 'errors'))->toBe(['smtpPassword' => 'required'])
            ->and($settings->smtpHost)->toBe('smtp.example.com')
            ->and($settings->smtpPassword)->toBe('mailbox password')
            // Sent again, or removed, the other server is saved.
            ->and(mailOperation($paths, $mailer, $admin, 'mail.update', mailInput(['smtpPassword' => 'another password'] + $change))->getStatusCode())->toBe(200)
            ->and(testContainer($paths)->mailSettings()->get()->smtpPassword)->toBe('another password')
            ->and(mailOperation($paths, $mailer, $admin, 'mail.update', mailInput(['smtpPassword' => '', 'clearSmtpPassword' => true, 'smtpHost' => 'smtp.example.org']))->getStatusCode())->toBe(200);
    })->with([
        'host' => [['smtpHost' => 'smtp.elsewhere.example']],
        'port' => [['smtpPort' => 2525]],
        'encryption' => [['smtpEncryption' => 'none']],
        'username' => [['smtpUsername' => 'someone else']],
        'host, with email off' => [['smtpHost' => 'smtp.elsewhere.example', 'transport' => 'off']],
    ]);

    it('validate the settings', function (): void {
        $paths = mailInstallation();
        $admin = signIn($paths);

        $response = mailOperation($paths, new FakeMailer(), $admin, 'mail.update', [
            'transport' => 'sendmail',
            'fromAddress' => 'not an address',
            'fromName' => "Acme\r\nBcc: someone@example.com",
            'panelUrl' => 'javascript:alert(1)',
            'smtpHost' => 'smtp.example.com; rm',
            'smtpPort' => 70000,
            'smtpEncryption' => 'ssl',
            'smtpPassword' => "a\nb",
        ]);
        $missing = mailOperation($paths, new FakeMailer(), $admin, 'mail.update', ['transport' => 'smtp']);

        expect($response->getStatusCode())->toBe(422)
            ->and(json($response, 'errors'))->toEqual([
                'transport' => 'invalid',
                'fromAddress' => 'invalid',
                'fromName' => 'invalid',
                'panelUrl' => 'invalid',
                'smtpHost' => 'invalid',
                'smtpPort' => 'invalid',
                'smtpEncryption' => 'invalid',
                'smtpPassword' => 'invalid',
            ])
            ->and(json($missing, 'errors'))->toEqual(['panelUrl' => 'required', 'smtpHost' => 'required']);
    });

    it('send a test email to the admin, or say why it failed', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        $admin = signIn($paths);

        $sent = mailOperation($paths, $mailer, $admin, 'mail.test', ['locale' => 'ca']);

        expect($sent->getStatusCode())->toBe(200)
            ->and(body($sent))->toBe(['sentTo' => 'ada@example.com'])
            ->and($mailer->sent)->toHaveCount(1)
            ->and($mailer->sent[0]->to)->toBe('ada@example.com')
            ->and($mailer->sent[0]->fromAddress)->toBe('noreply@cms.example.com')
            ->and($mailer->sent[0]->fromName)->toBe('Croon')
            ->and($mailer->sent[0]->subject)->toBe('Correu de prova de Croon');

        $mailer->failure = 'Expected response code "235" but got code "535".';
        $failed = mailOperation($paths, $mailer, $admin, 'mail.test');

        expect($failed->getStatusCode())->toBe(409)
            ->and(body($failed))->toMatchArray(['reason' => 'mail_failed', 'error' => 'Expected response code "235" but got code "535".']);
    });

    it('send no test email while email is off', function (): void {
        $paths = mailInstallation(MailTransport::Off);
        $mailer = new FakeMailer();

        $response = mailOperation($paths, $mailer, signIn($paths), 'mail.test');

        expect($response->getStatusCode())->toBe(409)
            ->and(json($response, 'reason'))->toBe('mail_off')
            ->and($mailer->sent)->toBe([]);
    });
});

describe('POST /api/auth/password-reset', function (): void {
    it('emails an active person a link that works once, after the response', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();

        $response = requestReset($paths, $mailer, ' ADA@example.com ', locale: 'es');
        $message = $mailer->sent[0] ?? throw new LogicException('No email was sent.');
        preg_match('~https://cms\.example\.com/site/admin/reset/([A-Za-z0-9_-]{43})~', $message->text, $match);
        $log = testContainer($paths)->connection()->fetchAll("SELECT operation, actor_name FROM croon_operation_log WHERE operation = 'auth.request_password_reset'");

        expect($response->getStatusCode())->toBe(202)
            ->and($mailer->sent)->toHaveCount(1)
            ->and($message->to)->toBe('ada@example.com')
            ->and($message->subject)->toBe('Restablece la contraseña de Croon')
            ->and($message->text)->toContain('Hola, Test Admin:')
            ->and($match)->toHaveCount(2)
            ->and($log)->toBe([['operation' => 'auth.request_password_reset', 'actor_name' => 'Test Admin']])
            ->and(json(request('GET', '/api/auth/links/' . ($match[1] ?? ''), $paths->root), 'purpose'))->toBe('reset');
    });

    it('sends the email only once the response is out', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        $application = new Application(new Container($paths, passwords: new PasswordHasher(TEST_PASSWORD_COST), mailer: $mailer, packages: testContainerPackages()));
        $request = Request::create('/api/auth/password-reset', 'POST', content: '{"email":"ada@example.com"}');
        $request->headers->set('Content-Type', 'application/json');

        $response = $application->handle($request);

        // Without PHP-FPM or LiteSpeed (as here), the response is sent whole and closes.
        expect($response->getStatusCode())->toBe(202)
            ->and($response->headers->get('Connection'))->toBe('close')
            ->and($response->headers->get('Content-Length'))->toBe((string) strlen((string) $response->getContent()))
            ->and($response->headers->hasCacheControlDirective('no-transform'))->toBeTrue()
            ->and($mailer->sent)->toBe([]);

        $application->terminate($request);

        expect($mailer->sent)->toHaveCount(1);
    });

    it('answers the same, and sends nothing, for an unknown, invited, or deactivated person', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        $admin = signIn($paths);
        operation($paths, $admin, 'users.invite', ['email' => 'grace@example.com', 'name' => 'Grace', 'role' => 'editor']);
        $edsger = createUser($paths, Role::Editor, 'edsger@example.com');
        operation($paths, $admin, 'users.deactivate', ['id' => $edsger->id]);
        $known = requestReset($paths, $mailer, 'ada@example.com');
        $mailer->sent = [];

        foreach (['nobody@example.com', 'grace@example.com', 'edsger@example.com'] as $email) {
            $response = requestReset($paths, $mailer, $email);

            expect($response->getStatusCode())->toBe($known->getStatusCode())
                ->and($response->getContent())->toBe($known->getContent());
        }

        expect($mailer->sent)->toBe([]);
    });

    it('answers the same, and sends nothing, for a person only a team lets in', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();
        createUser($paths, Role::Editor, 'grace@example.com');
        testTeam(false);
        $known = requestReset($paths, $mailer, 'ada@example.com');
        $mailer->sent = [];
        $suspended = requestReset($paths, $mailer, 'grace@example.com');

        expect($suspended->getStatusCode())->toBe($known->getStatusCode())
            ->and($suspended->getContent())->toBe($known->getContent())
            ->and($mailer->sent)->toBe([]);
    });

    it('builds the link from the panel address, never from the request\'s host', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();

        requestReset($paths, $mailer, 'ada@example.com', 'http://attacker.example/api/auth/password-reset', ['HTTP_X_FORWARDED_HOST' => 'attacker.example']);
        $text = $mailer->sent[0]->text ?? '';

        expect($text)->toContain('https://cms.example.com/site/admin/reset/')
            ->and($text)->not->toContain('attacker.example');
    });

    it('limits requests by email and by address', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();

        foreach (range(1, 3) as $attempt) {
            expect(requestReset($paths, $mailer, 'ada@example.com')->getStatusCode())->toBe(202);
        }

        $byEmail = requestReset($paths, $mailer, 'ada@example.com');

        foreach (range(1, 7) as $attempt) {
            requestReset($paths, $mailer, "person{$attempt}@example.com");
        }

        $byAddress = requestReset($paths, $mailer, 'someone@example.com');
        $elsewhere = requestReset($paths, $mailer, 'someone@example.com', server: ['REMOTE_ADDR' => '192.0.2.7']);

        expect($byEmail->getStatusCode())->toBe(429)
            ->and(json($byEmail, 'retryAfter'))->toBeGreaterThan(0)
            ->and($byAddress->getStatusCode())->toBe(429)
            ->and($elsewhere->getStatusCode())->toBe(202)
            ->and($mailer->sent)->toHaveCount(3);
    });

    it('is unavailable while email is off or there is no panel address', function (): void {
        $off = mailInstallation(MailTransport::Off);
        $unset = TemporaryInstallation::create(installed: true);
        createUser($unset, Role::Admin);
        $mailer = new FakeMailer();

        foreach ([$off, $unset] as $paths) {
            $response = requestReset($paths, $mailer, 'ada@example.com');

            expect($response->getStatusCode())->toBe(409)
                ->and(json($response, 'reason'))->toBe('mail_unavailable')
                ->and(json(request('GET', '/api/project', $paths->root), 'passwordReset'))->toBeFalse();
        }

        expect($mailer->sent)->toBe([])
            ->and(json(request('GET', '/api/project', mailInstallation()->root), 'passwordReset'))->toBeTrue();
    });

    it('validates the email and refuses other sites', function (): void {
        $paths = mailInstallation();
        $mailer = new FakeMailer();

        expect(json(requestReset($paths, $mailer, 'not an email'), 'errors'))->toBe(['email' => 'invalid'])
            ->and(requestReset($paths, $mailer, 'ada@example.com', server: ['HTTP_ORIGIN' => 'https://attacker.example'])->getStatusCode())->toBe(403)
            ->and(requestReset(TemporaryInstallation::create(), $mailer, 'ada@example.com')->getStatusCode())->toBe(503)
            ->and($mailer->sent)->toBe([]);
    });
});

it('does not let a failing email reach the person who asked', function (): void {
    $paths = mailInstallation();
    $mailer = new FakeMailer();
    $mailer->failure = 'Connection refused.';
    $log = ini_set('error_log', $paths->storage('errors.log'));

    try {
        $response = requestReset($paths, $mailer, 'ada@example.com');
    } finally {
        ini_set('error_log', is_string($log) ? $log : '');
    }

    expect($response->getStatusCode())->toBe(202)
        ->and((string) file_get_contents($paths->storage('errors.log')))->toContain('Connection refused.');
});

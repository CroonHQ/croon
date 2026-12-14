<?php

declare(strict_types=1);

use Croon\Mail\MailFailed;
use Croon\Mail\MailSettings;
use Croon\Mail\MailTexts;
use Croon\Mail\MailTransport;
use Croon\Mail\Message;
use Croon\Mail\PhpMailSender;
use Croon\Mail\SmtpSender;
use Croon\Mail\TransportMailer;

/**
 * Stands in for PHP's `mail()`: keeps what it is given and accepts it,
 * unless told to refuse.
 */
final class MailCapture
{
    /** @var list<array{to: string, subject: string, body: string, headers: string, parameters: string}> */
    public static array $calls = [];

    public static bool $accepts = true;

    public static function mail(string $to, string $subject, string $body, string $headers, string $parameters): bool
    {
        self::$calls[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers, 'parameters' => $parameters];

        return self::$accepts;
    }
}

function testMessage(string $fromName = 'Acme', string $subject = 'Restableix la contrasenya'): Message
{
    return new Message('noreply@example.com', $fromName, 'ada@example.com', 'Ada Lovelace', $subject, "Hola.\n\nAquest és l'enllaç.\n");
}

beforeEach(function (): void {
    MailCapture::$calls = [];
    MailCapture::$accepts = true;
});

it('hands a message to the mail function with every header encoded', function (): void {
    (new PhpMailSender('MailCapture::mail'))->send(testMessage("Acme\r\nBcc: victim@example.com", 'Àccents i ç'));
    $call = MailCapture::$calls[0] ?? throw new LogicException('mail() was not called.');

    expect($call['to'])->toBe('Ada Lovelace <ada@example.com>')
        ->and($call['subject'])->toStartWith('=?utf-8?')
        ->and($call['headers'])->toContain('From: ')
        ->and($call['headers'])->toContain('Content-Type: text/plain; charset=utf-8')
        ->and($call['headers'])->not->toContain("\r\nBcc:")
        ->and($call['headers'])->not->toMatch('/^(To|Subject):/m')
        ->and($call['headers'])->not->toEndWith("\r\n")
        ->and(quoted_printable_decode($call['body']))->toContain("Aquest és l'enllaç.")
        ->and($call['parameters'])->toBe('-fnoreply@example.com');
});

it('sends the HTML version beside the text when there is one', function (): void {
    $plain = testMessage();
    $message = new Message($plain->fromAddress, $plain->fromName, $plain->to, $plain->toName, $plain->subject, $plain->text, html: '<p>Aquest és l&#039;enllaç.</p>');
    (new PhpMailSender('MailCapture::mail'))->send($message);
    $call = MailCapture::$calls[0] ?? throw new LogicException('mail() was not called.');
    $body = quoted_printable_decode($call['body']);

    expect($call['headers'])->toContain('Content-Type: multipart/alternative')
        ->and($body)->toContain('Content-Type: text/plain; charset=utf-8')
        ->and($body)->toContain('Content-Type: text/html; charset=utf-8')
        ->and($body)->toContain("Aquest és l'enllaç.")
        ->and($body)->toContain('<p>Aquest és l&#039;enllaç.</p>');
});

it('tells when the server has turned the mail function off, or it refuses', function (): void {
    expect(fn() => (new PhpMailSender('croon_disabled_mail'))->send(testMessage()))
        ->toThrow(MailFailed::class, 'turned off PHP\'s mail function');

    MailCapture::$accepts = false;

    expect(fn() => (new PhpMailSender('MailCapture::mail'))->send(testMessage()))
        ->toThrow(MailFailed::class, 'did not accept');
});

it('refuses to send through SMTP without a host or a readable password, or while email is off', function (): void {
    $smtp = new SmtpSender();

    expect(fn() => $smtp->send(testMessage(), new MailSettings(MailTransport::Smtp)))
        ->toThrow(MailFailed::class, 'no SMTP server')
        ->and(fn() => $smtp->send(testMessage(), new MailSettings(MailTransport::Smtp, smtpHost: 'smtp.example.com', smtpUsername: 'web', smtpPasswordSet: true)))
        ->toThrow(MailFailed::class, 'another installation')
        ->and(fn() => (new TransportMailer())->send(testMessage(), new MailSettings(MailTransport::Off)))
        ->toThrow(MailFailed::class, 'turned off');
});

/**
 * Runs a server in another process that greets, never offers STARTTLS, and
 * records what it receives in `$log`. Returns the process and its port.
 *
 * @return array{resource, int}
 */
function fakeSmtpServer(string $log): array
{
    $script = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 10);
        fwrite($client, "220 fake ESMTP\r\n");
        $received = '';
        while (($line = fgets($client)) !== false) {
            $received .= $line;
            if (stripos($line, 'EHLO') === 0) {
                fwrite($client, "250-fake\r\n250 AUTH PLAIN LOGIN\r\n");
            } elseif (stripos($line, 'QUIT') === 0) {
                fwrite($client, "221 bye\r\n");
                break;
            } else {
                fwrite($client, "250 ok\r\n");
            }
        }
        file_put_contents($argv[1], $received);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $script, $log], [1 => ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new LogicException('The fake SMTP server did not start.');
    }

    return [$process, (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1)];
}

it('requires STARTTLS before signing in to a remote SMTP server, and not on this machine', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'smtp');
    [$process, $port] = fakeSmtpServer($log);
    // 127.1 is this machine, yet not named as such, so it counts as remote.
    $settings = new MailSettings(MailTransport::Smtp, smtpHost: '127.1', smtpPort: $port, smtpUsername: 'web', smtpPassword: 'secret');

    try {
        expect(fn() => (new SmtpSender())->send(testMessage(), $settings))->toThrow(MailFailed::class, 'STARTTLS');
    } finally {
        proc_close($process);
    }

    $received = (string) file_get_contents($log);
    unlink($log);

    expect($received)->toContain('EHLO')->and($received)->not->toContain('AUTH')->and($received)->not->toContain('secret');

    $log = tempnam(sys_get_temp_dir(), 'smtp');
    [$process, $port] = fakeSmtpServer($log);
    $local = new MailSettings(MailTransport::Smtp, smtpHost: 'localhost', smtpPort: $port, smtpUsername: 'web', smtpPassword: 'secret');

    try {
        // Without TLS the sign-in still goes on locally: the failure is the fake server's, not a refusal for TLS.
        expect(fn() => (new SmtpSender())->send(testMessage(), $local))->not->toThrow(MailFailed::class, 'STARTTLS');
    } finally {
        proc_close($process);
    }

    $received = (string) file_get_contents($log);
    unlink($log);

    expect($received)->toContain('AUTH');
});

it('writes emails in the language asked for, else the person\'s, else English', function (): void {
    expect(MailTexts::locale('ca', 'es'))->toBe('ca')
        ->and(MailTexts::locale('nl', 'es'))->toBe('es')
        ->and(MailTexts::locale(null, null))->toBe('en')
        ->and(MailTexts::passwordReset('en', 'Ada', 'ada@example.com', 'Acme', 'https://x/admin/reset/s')[1])->toStartWith("Hello Ada,\n")
        ->and(MailTexts::passwordReset('ca', '', 'ada@example.com', 'Acme', 'https://x/admin/reset/s')[0])->toBe('Restableix la contrasenya de Acme')
        ->and(MailTexts::passwordReset('de', 'Ada', 'ada@example.com', 'Acme', 'https://x/admin/reset/s')[1])->toStartWith("Hallo Ada,\n")
        ->and(MailTexts::passwordReset('pt', 'Ada', 'ada@example.com', 'Acme', 'https://x/admin/reset/s')[1])->toStartWith("Olá, Ada,\n");
});

it('takes the sender from the panel address unless one is entered', function (): void {
    $settings = new MailSettings(panelUrl: 'https://CMS.example.com:8443/site');

    expect($settings->senderAddress())->toBe('noreply@cms.example.com')
        ->and((new MailSettings(fromAddress: 'web@example.com'))->senderAddress())->toBe('web@example.com')
        ->and(MailSettings::panelAddress(' https://cms.example.com/site/ '))->toBe('https://cms.example.com/site')
        ->and(MailSettings::panelAddress('https://user@cms.example.com'))->toBeNull()
        ->and(MailSettings::panelAddress('https://cms.example.com/?next=/'))->toBeNull()
        ->and(fn() => (new MailSettings())->compose('Acme', 'ada@example.com', '', 'Hi', 'Hi'))->toThrow(MailFailed::class);
});

it('sends one message to several addresses, with where answers go', function (): void {
    $message = new Message('noreply@example.com', 'Acme', 'sales@example.com', '', 'New message', 'Hola', ['team@example.com'], 'ada@example.com');
    (new PhpMailSender('MailCapture::mail'))->send($message);
    $call = MailCapture::$calls[0] ?? throw new LogicException('mail() was not called.');

    expect($call['to'])->toBe('sales@example.com, team@example.com')
        ->and($call['headers'])->toContain('Reply-To: ada@example.com');
});

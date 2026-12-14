<?php

declare(strict_types=1);

/**
 * The pattern the root `.htaccess` serves certificate validation files with,
 * as a PHP regular expression on the request path.
 */
function certificateValidationPattern(): string
{
    $rules = (string) file_get_contents(dirname(__DIR__, 3) . '/.htaccess');

    preg_match('#^\s*RewriteRule \^(\\\\\.well-known/\S+) - \[L\]$#m', $rules, $match);

    return '#^/' . ($match[1] ?? 'missing') . '#';
}

it('serves certificate validation files before sending every other request to index.php', function (): void {
    $rules = (string) file_get_contents(dirname(__DIR__, 3) . '/.htaccess');
    $validation = (int) strpos($rules, 'RewriteRule ^\.well-known/');

    expect($validation)->toBeGreaterThan(0)
        ->and(substr($rules, 0, $validation))->toEndWith("RewriteCond %{REQUEST_FILENAME} -f\n    ")
        ->and($validation)->toBeLessThan((int) strpos($rules, 'RewriteRule ^ index.php [L]'));
});

it('lets a certificate authority read its tokens, and nothing else under .well-known', function (string $path, bool $served): void {
    expect(preg_match(certificateValidationPattern(), $path))->toBe($served ? 1 : 0);
})->with([
    'a Let\'s Encrypt token' => ['/.well-known/acme-challenge/LoqXcYV8q5ONbJQxbmR7SCTNo3tiAXDfowyjxAjEuX0', true],
    'AutoSSL\'s preliminary check' => ['/.well-known/cpanel-dcv/Q2xhdWRlVGVzdA', true],
    'an AutoSSL validation file' => ['/.well-known/pki-validation/8F3A2C1B9D7E6F5A4B3C2D1E0F9A8B7C.txt', true],
    'Croon\'s OAuth metadata' => ['/.well-known/oauth-protected-resource', false],
    'a script among the tokens' => ['/.well-known/acme-challenge/shell.php', false],
    'a script among the validation files' => ['/.well-known/pki-validation/shell.php', false],
    'a nested path' => ['/.well-known/acme-challenge/a/b', false],
]);

it('serves the same files with serve.php', function (): void {
    $router = (string) file_get_contents(dirname(__DIR__, 3) . '/serve.php');

    preg_match("#const CERTIFICATE_VALIDATION = '(.+)';#", $router, $match);

    expect(stripslashes($match[1] ?? ''))->toBe(certificateValidationPattern());
});

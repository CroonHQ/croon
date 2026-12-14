<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Outbound requests a package may make to the public internet, such as
 * Pro asking a video provider about a video, or a spam check about a
 * form's submission: a GET of a small document, a POST of a small form,
 * or a POST of JSON to an API with its own headers, over HTTPS, refused
 * for any address on a private network, as webhooks are sent. Croon's own
 * interface, so a package never handles the guard or the transport, and
 * its tests answer from memory. Operations get it
 * from their context (`OperationContext::http()`), and call it in
 * `PreparesAhead::prepare()`, so no database transaction waits for the
 * network. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface PublicHttp
{
    /**
     * Fetches `$url` (HTTPS only) without following redirects, within a
     * few seconds. Answers a status of null when the address is refused
     * (not HTTPS, credentials in it, a host that does not resolve or that
     * resolves to a private network), when no answer arrives in time, or
     * when the body is larger than `$maxBytes`.
     */
    public function get(string $url, int $maxBytes): PublicResponse;

    /**
     * Posts `$form` to `$url`, form-encoded, guarded as `get()` is and
     * answering as it does.
     *
     * @param  array<string, string>  $form
     */
    public function post(string $url, array $form, int $maxBytes): PublicResponse;

    /**
     * Posts `$json` to `$url` as `application/json` with `$headers` (such
     * as an API key: `['x-api-key' => …]`; a `Content-Type` among them
     * replaces the default; a name other than letters, digits, and hyphens,
     * or a value with a control character, sends nothing), guarded as
     * `get()` is and answering as it does, waiting up to `$timeoutSeconds`
     * (1 to 60) for the whole answer, as an AI provider may take a while to
     * write one.
     * Keep it well below the host's own time limit.
     *
     * @param  array<string, string>  $headers
     */
    public function postJson(string $url, string $json, array $headers, int $maxBytes, int $timeoutSeconds): PublicResponse;
}

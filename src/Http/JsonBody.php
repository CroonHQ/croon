<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Support\JsonObjects;
use JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads a JSON object request body. Requiring the JSON content type also
 * stops plain HTML forms on other sites from posting to the API.
 */
final class JsonBody
{
    /**
     * How deep a body may nest. Content reaches deepest: an operation's
     * `values` and a translated field put a value 4 levels down; each of
     * the 3 levels of blocks adds up to 6 more inside a field that embeds
     * them in a document of nodes (the document, its content, the node,
     * its attributes, `values`, and the field); and such a document adds
     * 2 levels per level of its nodes (20 at most, in Croon Pro's
     * structured text) plus 4 for a text's marks: about 70 in all. The cap
     * doubles that, so a field type's own limits answer first with a field
     * error (`too_deep`), and still keeps absurd bodies from being
     * decoded.
     */
    public const int MAXIMUM_DEPTH = 128;

    /**
     * @return array<mixed>
     *
     * @throws HttpError
     */
    public static function decode(Request $request): array
    {
        return self::read($request, static fn(string $json): mixed => json_decode($json, true, self::MAXIMUM_DEPTH, JSON_THROW_ON_ERROR));
    }

    /**
     * The body with the objects an array cannot tell from a list held as
     * `JsonObjects` holds them, for what takes content values.
     *
     * @return array<mixed>
     *
     * @throws HttpError
     */
    public static function decodeHoldingObjects(Request $request): array
    {
        return self::read($request, static fn(string $json): mixed => JsonObjects::members(JsonObjects::decode($json, self::MAXIMUM_DEPTH)));
    }

    /**
     * @param  callable(string): mixed  $decode
     * @return array<mixed>
     *
     * @throws HttpError
     */
    private static function read(Request $request, callable $decode): array
    {
        if ($request->getContentTypeFormat() !== 'json') {
            throw new HttpError(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'The request body must be JSON.');
        }

        try {
            $body = $decode($request->getContent());
        } catch (JsonException) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'The request body is not valid JSON.');
        }

        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'The request body must be a JSON object.');
        }

        return $body;
    }
}

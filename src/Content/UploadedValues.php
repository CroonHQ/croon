<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Http\JsonBody;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Support\JsonObjects;
use Croon\Validation\ValidationFailed;
use JsonException;

/**
 * Reads the values of a record from an upload (`purpose: "values"`), so an
 * agent that wrote them to a file sends the file from a shell and names the
 * upload instead of retyping long values into its call: the bytes never
 * pass through the model, so nothing is changed on the way. The upload must
 * be the actor's own, finished, and hold a JSON object of values by API
 * name, decoded as a request body is (a byte order mark some editors
 * write first is skipped), at most `MAX_BYTES`. An upload is read
 * once: reading removes it, so a call that fails leaves nothing counting
 * toward the actor's pending uploads, and trying again means sending the
 * file again.
 */
final readonly class UploadedValues
{
    /** The largest file of values: several long texts in every language. */
    public const int MAX_BYTES = 8_388_608;

    public function __construct(private ChunkedUploads $uploads) {}

    /**
     * The values the upload `$id` of `$actorId` holds, by API name, with
     * the objects an array cannot tell from a list held (see `JsonObjects`).
     *
     * @return array<mixed>
     *
     * @throws ValidationFailed `valuesUpload` → `not_found` (none of the actor's, gone after a day, or for
     *                          another purpose), `incomplete`, `invalid` (not a JSON object)
     */
    public function read(string $id, string $actorId): array
    {
        $upload = $this->uploads->find($id, $actorId);

        if ($upload === null || $upload->purpose !== Upload::VALUES) {
            throw new ValidationFailed(['valuesUpload' => 'not_found']);
        }

        if (! $upload->isComplete()) {
            throw new ValidationFailed(['valuesUpload' => 'incomplete']);
        }

        $json = (string) file_get_contents($this->uploads->path($upload));
        $json = str_starts_with($json, "\u{FEFF}") ? substr($json, 3) : $json;
        $this->uploads->remove($upload);

        try {
            $values = JsonObjects::members(JsonObjects::decode($json, JsonBody::MAXIMUM_DEPTH));
        } catch (JsonException) {
            throw new ValidationFailed(['valuesUpload' => 'invalid']);
        }

        if (! is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new ValidationFailed(['valuesUpload' => 'invalid']);
        }

        return $values;
    }
}

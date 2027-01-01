<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Database\Connection;
use Croon\Operations\OperationConflict;
use Croon\Support\Clock;
use Croon\Support\Slugifier;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use Croon\Validation\ValidationFailed;
use RuntimeException;
use Throwable;

/**
 * Adds, changes, replaces, and removes the assets of the media library.
 * A finished upload becomes an asset once its type is detected from its
 * content, its personal metadata is stripped (`MetadataStripper`), or, for
 * an SVG, everything but what draws (`SvgSanitizer`), and it is stored in
 * `media/` under a safe name: the uploaded name made a slug, with the
 * detected type's extension. The same file uploaded again is
 * refused as a duplicate unless the client insists, so the library offers
 * the asset it already has. An image too large for the server to process
 * may come with a reduced working copy (`WorkingCopies`). A sample file
 * stays one in development whatever is done to it; elsewhere, changing
 * its texts or focal point or replacing its file makes it an ordinary
 * one, as a sample record becomes someone's content when they change it.
 * Who may do what is decided by the operations that call it.
 *
 * A change that makes a new revision takes it in the database before it
 * writes a file there, and removes the files it leaves behind only once
 * the change is saved (`Connection::afterCommit()`): a change undone, for
 * whatever reason, finds the asset's files as they were.
 */
final readonly class AssetLibrary
{
    public const int ALT_MAX_LENGTH = 500;

    public const int TITLE_MAX_LENGTH = 200;

    /** Longest stem of a stored file name, in characters. */
    private const int STEM_MAX_LENGTH = 80;

    public function __construct(
        private AssetRepository $assets,
        private MediaFiles $files,
        private ChunkedUploads $uploads,
        private FileTypes $types,
        private MetadataStripper $stripper,
        private SvgSanitizer $svg,
        private Clock $clock,
        private WorkingCopies $copies,
        private Connection $connection,
        private bool $keepsSamples = false,
    ) {}

    /**
     * Turns a finished upload into an asset, filed in the folder
     * `$folderId` (the root when null), which the caller checked exists.
     * `$copy` is a finished upload of its working copy, kept only when the
     * server cannot process the image by itself; a duplicate leaves it
     * waiting, with the upload, for the client's choice. `$sample` marks
     * it as a sample file.
     *
     * @throws ValidationFailed `upload` → `incomplete`, `unsupported_type`, `invalid_file`; `copy` → see `WorkingCopies::inspect()`
     * @throws OperationConflict `duplicate`, with the `assetId` it duplicates
     */
    public function create(Upload $upload, string $actorId, bool $allowDuplicate, ?string $folderId = null, ?Upload $copy = null, bool $sample = false): Asset
    {
        [$type, $hash] = $this->inspect($upload);
        $duplicate = $this->assets->findByHash($hash);

        if ($duplicate !== null && ! $allowDuplicate) {
            throw new OperationConflict('duplicate', ['assetId' => $duplicate->id]);
        }

        return $this->add(Uuid::v7(), $upload, $type, $hash, $actorId, $folderId, $copy, sample: $sample);
    }

    /**
     * Turns a finished upload into an asset that keeps an ID it has in
     * another installation, with its texts (by language, cut to their
     * longest) and focal point, as a production seeder carries it: checked
     * and stored as any upload is, and never refused as a duplicate, since
     * records there name it by its ID. Its type is told with `$file`, its
     * stored name there, so a text stored as `txt` stays one whatever its
     * uploaded name says.
     *
     * @param  array<string, string>  $alt
     * @param  array<string, string>  $title
     *
     * @throws ValidationFailed `upload` → `incomplete`, `unsupported_type`, `invalid_file`
     */
    public function import(string $id, Upload $upload, string $file, array $alt, array $title, ?FocalPoint $focalPoint, ?string $folderId, string $actorId): Asset
    {
        [$type, $hash] = $this->inspect($upload, $file);

        return $this->add($id, $upload, $type, $hash, $actorId, $folderId, null, self::cut($alt, self::ALT_MAX_LENGTH), self::cut($title, self::TITLE_MAX_LENGTH), $focalPoint);
    }

    /**
     * Texts by language, each cut to `$length` characters.
     *
     * @param  array<string, string>  $texts
     * @return array<string, string>
     */
    private static function cut(array $texts, int $length): array
    {
        $cut = [];

        foreach ($texts as $locale => $text) {
            $cut[$locale] = mb_substr($text, 0, $length);
        }

        return $cut;
    }

    /**
     * Stores a checked upload as the asset `$id` and records it; nothing
     * stays on disk when recording fails.
     *
     * @param  array<string, string>  $alt
     * @param  array<string, string>  $title
     */
    private function add(string $id, Upload $upload, FileType $type, string $hash, string $actorId, ?string $folderId, ?Upload $copy, array $alt = [], array $title = [], ?FocalPoint $focalPoint = null, bool $sample = false): Asset
    {
        $now = Timestamp::format($this->clock->now());
        [$width, $height, $orientation] = $this->dimensions($upload, $type);
        $workingCopy = $this->copies->inspect($copy, $type->mime, $width, $height);
        $asset = new Asset($id, $type->kind, $type->mime, 0, $upload->name, self::fileName($upload->name, $type), $width, $height, $orientation, $hash, $focalPoint, $alt, $title, 1, $actorId, $actorId, $now, $now, $folderId, $workingCopy, $sample);
        $asset = $this->storeFiles($asset, $upload, $type, $copy);

        try {
            $this->assets->insert($asset);
        } catch (Throwable $exception) {
            $this->files->remove($asset->id);

            throw $exception;
        }

        $this->removeUploads($upload, $copy);

        return $asset;
    }

    /**
     * Changes alt texts and titles (by language; null keeps them) and the
     * focal point (when `$setsFocalPoint`; null for the centre). Moving the
     * focal point makes a new revision: the original and its working copy
     * are copied under it, and the old one and its sizes go once the change
     * is saved; sizes are made again on request.
     *
     * @param  array<string, string>|null  $alt
     * @param  array<string, string>|null  $title
     *
     * @throws OperationConflict `changed` when another change made a new revision since `$asset` was read
     */
    public function update(Asset $asset, ?array $alt, ?array $title, bool $setsFocalPoint, ?FocalPoint $focalPoint, string $actorId): Asset
    {
        $moved = $setsFocalPoint && $focalPoint?->toArray() !== $asset->focalPoint?->toArray();
        $unchanged = ! $moved && ($alt === null || $alt === $asset->alt) && ($title === null || $title === $asset->title);
        $updated = new Asset(
            $asset->id,
            $asset->kind,
            $asset->mime,
            $asset->size,
            $asset->name,
            $asset->file,
            $asset->width,
            $asset->height,
            $asset->orientation,
            $asset->hash,
            $setsFocalPoint ? $focalPoint : $asset->focalPoint,
            $alt ?? $asset->alt,
            $title ?? $asset->title,
            $asset->revision + ($moved ? 1 : 0),
            $asset->createdBy,
            $actorId,
            $asset->createdAt,
            Timestamp::format($this->clock->now()),
            $asset->folderId,
            $asset->copy,
            $asset->sample && ($this->keepsSamples || $unchanged),
            $asset->placeholder,
        );

        return $this->connection->transaction(function () use ($asset, $updated, $moved): Asset {
            if (! $moved) {
                // Only the texts are written, so a replacement saved since is never undone.
                if ($this->assets->updateTexts($updated) === 0 && $this->assets->currentRevision($asset->id) !== $asset->revision) {
                    throw new OperationConflict('changed');
                }

                return $updated;
            }

            $this->reserveRevision($asset, $updated);
            $this->files->copyOriginal($asset, $updated);
            $this->assets->update($updated);

            // Its making may have been reading the file that goes with the old revision.
            if ($asset->placeholder === null) {
                $this->assets->renewPlaceholder($asset->id);
            }

            // A new revision: crops of the old focal point go, once nothing can bring it back.
            $this->connection->afterCommit(fn() => $this->files->removeEarlierRevisions($updated));

            return $updated;
        });
    }

    /**
     * Replaces an asset's file with a finished upload of the same kind,
     * keeping its ID, texts, and focal point, so every record using it
     * shows the new file. Its derived sizes are made again. With `$accepts`,
     * given the new file's media type, width, and height, the file must
     * also pass it, which answers an error code or null (an icon must
     * stay a fit icon); and it may not be of `$refusedTypes`, as a sharing
     * image may not become an SVG, nor have an extension outside
     * `$extensions`, the ones its fields take. `$copy` is as in `create()`; the earlier
     * file's working copy goes with its revision. `$file` is as in
     * `import()`, for a file another installation stored.
     *
     * @param  (callable(string, ?int, ?int): ?string)|null  $accepts
     * @param  list<string>  $refusedTypes
     * @param  list<string>|null  $extensions  null for any
     *
     * @throws ValidationFailed `upload` → as `create()`, `kind_mismatch`, `unsupported_type`, `extension_not_allowed`, or the error of `$accepts`; `copy` → as `create()`
     * @throws OperationConflict `changed` when another change made a new revision since `$asset` was read
     */
    public function replace(Asset $asset, Upload $upload, string $actorId, ?callable $accepts = null, array $refusedTypes = [], ?Upload $copy = null, ?array $extensions = null, ?string $file = null): Asset
    {
        [$type, $hash] = $this->inspect($upload, $file);

        if ($type->kind !== $asset->kind) {
            throw new ValidationFailed(['upload' => 'kind_mismatch']);
        }

        if (in_array($type->mime, $refusedTypes, true)) {
            throw new ValidationFailed(['upload' => 'unsupported_type']);
        }

        if ($extensions !== null && ! in_array($type->extension, $extensions, true)) {
            throw new ValidationFailed(['upload' => 'extension_not_allowed']);
        }

        [$width, $height, $orientation] = $this->dimensions($upload, $type);
        $error = $accepts === null ? null : $accepts($type->mime, $width, $height);

        if ($error !== null) {
            throw new ValidationFailed(['upload' => $error]);
        }

        $workingCopy = $this->copies->inspect($copy, $type->mime, $width, $height);
        $next = new Asset(
            $asset->id,
            $type->kind,
            $type->mime,
            0,
            $upload->name,
            self::fileName($upload->name, $type),
            $width,
            $height,
            $orientation,
            $hash,
            $asset->focalPoint,
            $asset->alt,
            $asset->title,
            $asset->revision + 1,
            $asset->createdBy,
            $actorId,
            $asset->createdAt,
            Timestamp::format($this->clock->now()),
            $asset->folderId,
            $workingCopy,
            $asset->sample && $this->keepsSamples,
        );

        return $this->connection->transaction(function () use ($asset, $next, $upload, $type, $copy): Asset {
            $this->reserveRevision($asset, $next);
            $replaced = $this->storeFiles($next, $upload, $type, $copy);
            $this->assets->update($replaced);
            $this->assets->renewPlaceholder($replaced->id);
            // The new file has a revision of its own: the earlier one and its sizes go, and
            // the uploads, once the change is saved; until then a retry can use them again.
            $this->connection->afterCommit(fn() => $this->files->removeEarlierRevisions($replaced));
            $this->connection->afterCommit(fn() => $this->removeUploads($upload, $copy));

            return $replaced;
        });
    }

    /**
     * Takes `$next`'s revision for `$asset`, the asset as it was read,
     * before any file is written under it, and clears what a change undone
     * before it was saved may have left there.
     *
     * @throws OperationConflict `changed` when another change took it first
     */
    private function reserveRevision(Asset $asset, Asset $next): void
    {
        if (! $this->assets->reserveNextRevision($asset)) {
            throw new OperationConflict('changed');
        }

        $this->files->removeRevision($next);
    }

    /**
     * Removes an asset, and its files once that is saved; the caller
     * checked it is not used.
     */
    public function delete(Asset $asset): void
    {
        $this->assets->delete($asset->id);
        $this->connection->afterCommit(fn() => $this->files->remove($asset->id));
    }

    /**
     * The upload's type, detected from its content and, where that does not
     * settle it, its name or `$file`, the one it was stored under before;
     * and its SHA-256 hash.
     *
     * @return array{0: FileType, 1: string}
     *
     * @throws ValidationFailed
     */
    private function inspect(Upload $upload, ?string $file = null): array
    {
        if (! $upload->isComplete()) {
            throw new ValidationFailed(['upload' => 'incomplete']);
        }

        $path = $this->uploads->path($upload);
        try {
            $type = $this->types->detect($path, $file ?? $upload->name) ?? throw new ValidationFailed(['upload' => 'unsupported_type']);
        } catch (UnreadableFile) {
            throw new ValidationFailed(['upload' => 'invalid_file']);
        }

        $hash = hash_file('sha256', $path);

        return [$type, is_string($hash) ? $hash : throw new RuntimeException('Could not read the upload.')];
    }

    /**
     * An image's width, height, and EXIF orientation, with width and height
     * as it shows once turned; nulls and 1 for other kinds, and for an SVG
     * whose size its root does not give.
     *
     * @return array{0: int|null, 1: int|null, 2: int}
     */
    private function dimensions(Upload $upload, FileType $type): array
    {
        if (! $type->isImage()) {
            return [null, null, 1];
        }

        $path = $this->uploads->path($upload);

        if ($type->mime === SvgSanitizer::MIME) {
            try {
                return [...$this->svg->dimensions($path), 1];
            } catch (UnreadableFile) {
                throw new ValidationFailed(['upload' => 'invalid_file']);
            }
        }

        $size = getimagesize($path);

        try {
            $orientation = $this->stripper->orientation($path, $type);
        } catch (UnreadableFile) {
            throw new ValidationFailed(['upload' => 'invalid_file']);
        }

        if ($size === false) {
            throw new ValidationFailed(['upload' => 'invalid_file']);
        }

        return $orientation >= 5 ? [$size[1], $size[0], $orientation] : [$size[0], $size[1], $orientation];
    }

    /**
     * Stores the asset's original and, when it keeps one, its working copy:
     * both of them or neither.
     */
    private function storeFiles(Asset $asset, Upload $upload, FileType $type, ?Upload $copy): Asset
    {
        $stored = $this->store($asset, $upload, $type);

        try {
            $this->copies->store($stored, $copy);
        } catch (Throwable $exception) {
            $this->files->removeRevision($stored);

            throw $exception;
        }

        return $stored;
    }

    /**
     * Removes the uploads an asset was made from; a working copy it did not
     * need goes too.
     */
    private function removeUploads(Upload $upload, ?Upload $copy): void
    {
        $this->uploads->remove($upload);

        if ($copy !== null) {
            $this->uploads->remove($copy);
        }
    }

    /**
     * Stores the upload as the asset's original, without its personal
     * metadata (an SVG sanitized), and returns the asset with the stored
     * file's size. The stored file is detected and scanned again before it
     * takes its place, since bytes that were apart may now be next to each
     * other.
     *
     * @throws ValidationFailed `upload: invalid_file` when the file's structure cannot be read, or the stored file fails its checks
     */
    private function store(Asset $asset, Upload $upload, FileType $type): Asset
    {
        try {
            $this->files->storeOriginal($asset, function (string $path) use ($asset, $upload, $type): void {
                if ($type->mime === SvgSanitizer::MIME) {
                    $this->svg->sanitize($this->uploads->path($upload), $path);
                } else {
                    $this->stripper->strip($this->uploads->path($upload), $path, $type);
                }

                // Removing metadata joins what was around it: check the bytes that are stored.
                if ($this->types->detect($path, $asset->file)?->mime !== $type->mime) {
                    throw new UnreadableFile('The stored file is not what was uploaded.');
                }
            });
        } catch (UnreadableFile) {
            throw new ValidationFailed(['upload' => 'invalid_file']);
        }

        clearstatcache(true, $this->files->originalPath($asset));
        $size = (int) filesize($this->files->originalPath($asset));

        return new Asset(
            $asset->id,
            $asset->kind,
            $asset->mime,
            $size,
            $asset->name,
            $asset->file,
            $asset->width,
            $asset->height,
            $asset->orientation,
            $asset->hash,
            $asset->focalPoint,
            $asset->alt,
            $asset->title,
            $asset->revision,
            $asset->createdBy,
            $asset->updatedBy,
            $asset->createdAt,
            $asset->updatedAt,
            $asset->folderId,
            $asset->copy,
            $asset->sample,
        );
    }

    /**
     * A safe stored name: the uploaded name's stem as a slug (`Món 1.JPG`
     * → `mon-1.jpg`), or `file` when nothing is left, with the extension of
     * the detected type.
     */
    private static function fileName(string $name, FileType $type): string
    {
        $stem = rtrim(substr((new Slugifier())->slug(pathinfo($name, PATHINFO_FILENAME)), 0, self::STEM_MAX_LENGTH), '-');

        return ($stem === '' ? 'file' : $stem) . '.' . $type->extension;
    }
}

<?php

declare(strict_types=1);

namespace Croon\Example;

use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaReader;
use Croon\Schema\Seeders\SeederFiles;
use JsonException;
use LogicException;

/**
 * The example project that ships with Croon, for an installation started
 * with it to try the product: a small studio's site made of sample
 * content. It is kept in `project/`, in the formats an installation
 * already reads:
 *
 * - `project.json` and `models/` are schema files. Their model IDs never
 *   change from one release to the next: an installation has the example
 *   exactly while its schema holds one of them, with no other mark, so a
 *   backup, a package, or a move to another server keeps saying so.
 * - `seeders/` holds one seeder file per record, each marked as a sample,
 *   with every translated value in English and in each language of
 *   `project.json`; the installation keeps English and one of the others.
 *   They are read from here, never from `schema/seeders/`: the records
 *   are samples, not initial data of the project.
 * - `example.json` holds what those formats do not carry: the shape and
 *   colours of each image, which are drawn on installing instead of
 *   shipped, the records whose publication is planned and in how many
 *   days, and the note the dashboard shows.
 */
final readonly class ExampleProject
{
    private const string FOLDER = __DIR__ . '/project';

    public function __construct(private SchemaReader $reader) {}

    /**
     * The example's schema, with every language its texts are written in.
     */
    public function schema(): Schema
    {
        return (new SchemaFiles(self::FOLDER, $this->reader))->load();
    }

    /**
     * The IDs of its models, blocks included.
     *
     * @return list<string>
     */
    public function modelIds(): array
    {
        $ids = [];

        foreach (glob(self::FOLDER . '/models/*.json') ?: [] as $path) {
            $id = self::json($path)['id'] ?? null;

            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Its records, as seeder files.
     */
    public function seeders(): SeederFiles
    {
        return new SeederFiles(self::FOLDER);
    }

    /**
     * The shape (`16:9`) and the colours (`SamplePicture`'s variant) of
     * each image, by asset ID.
     *
     * @return array<string, array{ratio: string, variant: int}>
     */
    public function pictures(): array
    {
        $pictures = [];

        foreach (self::map(self::manifest()['pictures'] ?? null) as $id => $picture) {
            if (is_array($picture) && is_string($picture['ratio'] ?? null) && is_int($picture['variant'] ?? null)) {
                $pictures[$id] = ['ratio' => $picture['ratio'], 'variant' => $picture['variant']];
            }
        }

        return $pictures;
    }

    /**
     * In how many days each record with a planned publication is
     * published, counted from the installation, by record ID.
     *
     * @return array<string, int>
     */
    public function scheduled(): array
    {
        return array_filter(self::map(self::manifest()['scheduled'] ?? null), is_int(...));
    }

    /**
     * The dashboard note of an installation with the example, in Markdown.
     */
    public function note(): string
    {
        $note = self::manifest()['note'] ?? null;

        return is_string($note) ? $note : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return self::json(self::FOLDER . '/example.json');
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $path): array
    {
        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException(sprintf('The example project file %s does not read.', basename($path)), previous: $exception);
        }

        return self::map($data);
    }
}

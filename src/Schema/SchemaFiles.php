<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Validation\ValidationFailed;
use JsonException;
use RuntimeException;

/**
 * Reads and writes the schema folder: `project.json` with the content
 * languages, the editorial menu, and the model order, and one canonical JSON file per model,
 * named after its API name. The files are the source of truth; the
 * database only records which version of them it has applied (its hash
 * and a snapshot of these same files, see `SchemaState`).
 */
final readonly class SchemaFiles
{
    public const string PROJECT_FILE = 'project.json';

    /**
     * The format of the schema files this Croon reads. `project.json` may
     * name it (`format`); Croon never writes it, so the files of every
     * installation stay as they are until a later Croon needs to say more.
     */
    private const int FORMAT = 1;

    public function __construct(
        private string $folder,
        private SchemaReader $reader,
    ) {}

    /**
     * @throws SchemaInvalid
     */
    public function load(): Schema
    {
        return $this->parse($this->read());
    }

    /**
     * The schema folder as it is on disk: `project.json`, when there is
     * one, and each `models/*.json`, as their text by path.
     *
     * @return array<string, string>
     */
    public function read(): array
    {
        $files = [];

        if (is_file($this->folder . '/' . self::PROJECT_FILE)) {
            $files[self::PROJECT_FILE] = (string) file_get_contents($this->folder . '/' . self::PROJECT_FILE);
        }

        foreach (glob($this->folder . '/models/*.json') ?: [] as $path) {
            $files['models/' . basename($path)] = (string) file_get_contents($path);
        }

        return $files;
    }

    /**
     * Reads a schema from file texts by path, as `read()` gives them or as
     * the applied schema was kept (see `SchemaState`), checking it as a
     * whole: both are read by the same rules, so they compare alike.
     * Paths other than `project.json` and `models/*.json` are ignored.
     *
     * @param  array<string, string>  $files
     *
     * @throws SchemaInvalid
     */
    public function parse(array $files): Schema
    {
        $errors = [];
        [$locales, $navigation, $order] = $this->parseProject($files[self::PROJECT_FILE] ?? null, $errors);

        if (in_array('newer_format', $errors, true)) {
            throw new SchemaInvalid($errors, self::linesOf($errors, $files));
        }

        $schema = new Schema(locales: $locales);
        $models = [];
        $paths = array_filter(array_keys($files), static fn(string $file): bool => preg_match('#^models/[^/]+\.json$#', $file) === 1);
        sort($paths, SORT_STRING);

        foreach ($paths as $file) {
            try {
                $data = json_decode($files[$file], true, 64, JSON_THROW_ON_ERROR);
                $model = $this->reader->file(is_array($data) ? $data : []);

                if ($file !== self::fileOf($model)) {
                    $errors["{$file}: apiKey"] = 'file_name_mismatch';
                }

                $models[] = $model;
            } catch (JsonException) {
                $errors["{$file}"] = 'invalid_json';
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors["{$file}: {$key}"] = $code;
                }
            }
        }

        foreach ($models as $model) {
            try {
                $schema = $schema->withModel($model);
            } catch (ValidationFailed) {
                $errors[self::fileOf($model) . ': apiKey'] ??= 'taken';
            }
        }

        foreach ($models as $model) {
            if ($schema->model($model->id) !== $model) {
                $errors[self::fileOf($model) . ': id'] ??= 'taken';
            }
        }

        $errors += $this->referenceErrors($schema);

        if ($errors !== []) {
            throw new SchemaInvalid($errors, self::linesOf($errors, $files));
        }

        // Entries of models the files no longer have are dropped (see `Schema`).
        return $schema->withNavigation($navigation)->withModelOrder($order);
    }

    /**
     * The applied schema, read from its snapshot by the same rules as the
     * files; null without one, or when it no longer reads (a field this
     * version cannot read).
     */
    public function applied(SchemaState $state): ?Schema
    {
        $files = $state->appliedFiles();

        if ($files === null) {
            return null;
        }

        try {
            return $this->parse($files);
        } catch (SchemaInvalid) {
            return null;
        }
    }

    /**
     * The line of each error's JSON path in its file, for errors that name
     * a path in a file that decodes.
     *
     * @param  array<string, string>  $errors
     * @param  array<string, string>  $files
     * @return array<string, int>
     */
    private static function linesOf(array $errors, array $files): array
    {
        $lines = [];

        foreach (array_keys($errors) as $key) {
            [$file, $path] = array_pad(explode(': ', $key, 2), 2, null);
            $text = $files[$file] ?? null;

            if ($path === null || $text === null || ! json_validate($text)) {
                continue;
            }

            $line = JsonLines::of($text, $path);

            if ($line !== null) {
                $lines[$key] = $line;
            }
        }

        return $lines;
    }

    /**
     * The files `save()` writes for a schema, by path: `project.json` and
     * one file per model, in canonical form.
     *
     * @return array<string, string>
     */
    public static function filesOf(Schema $schema): array
    {
        $files = [self::PROJECT_FILE => self::encodeProject($schema)];

        foreach ($schema->models() as $model) {
            $files[self::fileOf($model)] = self::encode($model);
        }

        return $files;
    }

    /**
     * Writes the files of every model that changed between `$before` and
     * `$after` and removes the files of models that are gone.
     */
    public function save(Schema $before, Schema $after): void
    {
        $this->prepareFolder();

        $project = self::encodeProject($after);

        if (self::encodeProject($before) !== $project || ! is_file($this->folder . '/' . self::PROJECT_FILE)) {
            $this->write(self::PROJECT_FILE, $project);
        }

        foreach ($after->models() as $model) {
            $previous = $before->model($model->id);

            $json = self::encode($model);

            if ($previous !== null && self::encode($previous) === $json) {
                continue;
            }

            $renamed = $previous !== null && self::fileOf($previous) !== self::fileOf($model);

            // On file systems that ignore case, `News.json` and `news.json` are
            // one file: remove the old name before writing the new one.
            if ($renamed && strcasecmp(self::fileOf($previous), self::fileOf($model)) === 0) {
                $this->delete(self::fileOf($previous));
                $renamed = false;
            }

            $this->write(self::fileOf($model), $json);

            if ($renamed) {
                $this->delete(self::fileOf($previous));
            }
        }

        foreach ($before->models() as $model) {
            if ($after->model($model->id) === null) {
                $this->delete(self::fileOf($model));
            }
        }
    }

    /**
     * Languages, the editorial menu, and the model order from the text of
     * `project.json`; no file (null) means the default languages, no menu,
     * and models in API name order.
     *
     * @param  array<string, string>  $errors
     * @return array{non-empty-list<Locale>, Navigation, ModelOrder}
     */
    private function parseProject(?string $text, array &$errors): array
    {
        if ($text === null) {
            return [self::defaultLocales(), new Navigation(), new ModelOrder()];
        }

        try {
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $errors[self::PROJECT_FILE] = 'invalid_json';

            return [self::defaultLocales(), new Navigation(), new ModelOrder()];
        }

        $data = is_array($data) ? $data : [];
        $locales = Locales::parse($data['locales'] ?? null, allowBareCodes: true);
        $navigation = new Navigation();

        if ($locales === null) {
            $errors[self::PROJECT_FILE . ': locales'] = 'invalid';
        }

        // What a newer format says may not read as this one's.
        if (array_key_exists('format', $data)) {
            $format = $data['format'];

            if (! is_int($format) || $format < 1) {
                $errors[self::PROJECT_FILE . ': format'] = 'invalid';
            } elseif ($format > self::FORMAT) {
                $errors[self::PROJECT_FILE . ': format'] = 'newer_format';

                return [self::defaultLocales(), new Navigation(), new ModelOrder()];
            }
        }

        foreach (array_diff(array_keys($data), ['format', 'locales', 'navigation', 'modelOrder']) as $key) {
            $errors[self::PROJECT_FILE . ": {$key}"] = 'unknown';
        }

        if (array_key_exists('navigation', $data)) {
            try {
                $navigation = Navigation::read($data['navigation']);
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors[self::PROJECT_FILE . ': ' . ($key === 'navigation' ? $key : "navigation.{$key}")] = $code;
                }
            }
        }

        $order = new ModelOrder();

        if (array_key_exists('modelOrder', $data)) {
            try {
                $order = ModelOrder::read($data['modelOrder']);
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors[self::PROJECT_FILE . ': ' . ($key === 'modelOrder' ? $key : "modelOrder.{$key}")] = $code;
                }
            }
        }

        return [$locales ?? self::defaultLocales(), $navigation, $order];
    }

    /**
     * The languages of an installation without `project.json`: English only.
     *
     * @return non-empty-list<Locale>
     */
    private static function defaultLocales(): array
    {
        return (new Schema())->locales;
    }

    /**
     * Canonical contents of `project.json`: the languages, then the menu
     * when it arranges anything, then the model order once arranged.
     */
    public static function encodeProject(Schema $schema): string
    {
        $project = ['locales' => $schema->locales];

        $navigation = $schema->storedNavigation();

        if ($navigation !== null) {
            $project['navigation'] = $navigation;
        }

        $order = $schema->storedModelOrder();

        if ($order !== null) {
            $project['modelOrder'] = $order;
        }

        return CanonicalJson::encode($project, pretty: true) . "\n";
    }

    /**
     * Canonical file contents of a model.
     */
    public static function encode(Model $model): string
    {
        return CanonicalJson::encode($model, pretty: true) . "\n";
    }

    public static function fileOf(Model $model): string
    {
        return 'models/' . $model->apiKey . '.json';
    }

    /**
     * References must point at existing models of a kind the field type
     * accepts, and at existing fields of the same model of a type it
     * accepts; blocks, forms, conditions, and generations follow their own
     * rules.
     *
     * @return array<string, string>
     */
    public function referenceErrors(Schema $schema): array
    {
        $errors = [];

        foreach ($this->brokenReferences($schema) as ['model' => $model, 'index' => $index, 'key' => $key]) {
            $errors[self::fileOf($model) . ": fields.{$index}.{$key}"] = 'invalid_reference';
        }

        foreach ($this->kindProblems($schema) as ['model' => $model, 'index' => $index, 'key' => $key, 'code' => $code]) {
            $errors[self::fileOf($model) . ": fields.{$index}.{$key}"] ??= $code;
        }

        foreach ([...$this->conditionProblems($schema), ...$schema->generationProblems()] as ['model' => $model, 'path' => $path, 'key' => $key, 'code' => $code]) {
            $errors[self::fileOf($model) . ": {$path}.{$key}"] ??= $code;
        }

        return $errors;
    }

    /**
     * Conditions that cannot hold (see `Schema::conditionProblems()`).
     *
     * @return list<array{model: Model, target: Field|Section, path: string, key: string, code: string}>
     */
    public function conditionProblems(Schema $schema): array
    {
        return $schema->conditionProblems($this->reader->types());
    }

    /**
     * Fields that break the rules of blocks or forms (see `Schema::kindProblems()`).
     *
     * @return list<array{model: Model, index: int, key: string, code: string}>
     */
    public function kindProblems(Schema $schema): array
    {
        return $schema->kindProblems($this->reader->types());
    }

    /**
     * @return list<array{model: Model, index: int, key: string}>
     */
    public function brokenReferences(Schema $schema): array
    {
        return $schema->brokenReferences($this->reader->types());
    }

    private function prepareFolder(): void
    {
        if (! is_dir($this->folder . '/models') && ! mkdir($this->folder . '/models', 0o775, true) && ! is_dir($this->folder . '/models')) {
            throw new RuntimeException(sprintf('Cannot create %s/models.', $this->folder));
        }

        if (! is_file($this->folder . '/.htaccess')) {
            $this->write('.htaccess', "# The schema is never served, even without mod_rewrite.\nRequire all denied\n");
        }
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->folder . '/' . $file;
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }
    }

    private function delete(string $file): void
    {
        $path = $this->folder . '/' . $file;

        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException(sprintf('Could not delete %s.', $path));
        }
    }
}

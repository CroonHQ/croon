<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Config\DatabaseConfig;
use Croon\Paths;
use Croon\Users\Role;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation with a small content structure, signed in as an admin:
 * `category` (public) and `news` (not public) with every kind of field, in
 * Catalan (primary) and English.
 */
final readonly class ContentFixture
{
    /**
     * @param  array<string, string>  $fields  field API name => field ID
     */
    private function __construct(
        public Paths $paths,
        public string $session,
        public string $categoryModel,
        public string $newsModel,
        public string $pageModel,
        public array $fields,
    ) {}

    public static function create(?DatabaseConfig $database = null): self
    {
        $paths = TemporaryInstallation::create(installed: true, database: $database);
        createUser($paths, Role::Admin);
        $session = signIn($paths);
        $call = static fn(string $name, array $input): Response => self::call($paths, $session, $name, $input);
        $id = static fn(Response $response, string $path): string => is_string(json($response, $path))
            ? (string) json($response, $path)
            : throw new LogicException("No {$path}.");

        self::setLocales($paths, $session, ['en' => 'public', 'es' => 'hidden']);
        $category = $id($call('models.create', ['apiKey' => 'category', 'kind' => 'collection', 'label' => 'Categories', 'publicRead' => true]), 'model.id');
        $news = $id($call('models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']), 'model.id');
        $page = $id($call('models.create', ['apiKey' => 'home', 'kind' => 'singleton', 'label' => 'Home', 'publicRead' => true]), 'model.id');

        $fields = [];
        $fields['name'] = $id($call('fields.create', ['modelId' => $category, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true]), 'field.id');
        $fields['heading'] = $id($call('fields.create', ['modelId' => $page, 'apiKey' => 'heading', 'type' => 'text', 'label' => 'Heading', 'localized' => true]), 'field.id');

        foreach ([
            ['apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'localized' => true],
            ['apiKey' => 'price', 'type' => 'number', 'label' => 'Price'],
            ['apiKey' => 'featured', 'type' => 'boolean', 'label' => 'Featured'],
            ['apiKey' => 'tags', 'type' => 'multiSelect', 'label' => 'Tags', 'settings' => ['options' => [['value' => 'red', 'label' => 'Red'], ['value' => 'blue', 'label' => 'Blue']]]],
            ['apiKey' => 'category', 'type' => 'relation', 'label' => 'Category', 'settings' => ['models' => [$category]]],
            ['apiKey' => 'body', 'type' => 'longText', 'label' => 'Body'],
        ] as $field) {
            $fields[$field['apiKey']] = $id($call('fields.create', ['modelId' => $news] + $field), 'field.id');
        }

        return new self($paths, $session, $category, $news, $page, $fields);
    }

    /**
     * Runs an operation that must succeed.
     *
     * @param  array<mixed>  $input
     */
    private static function call(Paths $paths, string $session, string $name, array $input): Response
    {
        $response = operation($paths, $session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));

        if ($response->getStatusCode() !== 200) {
            throw new LogicException("{$name} failed: " . $response->getContent());
        }

        return $response;
    }

    /**
     * Sets whether English and Spanish are `public` or `hidden`; Catalan
     * stays the primary language.
     *
     * @param  array{en?: string, es?: string}  $statuses
     */
    public function localeStatuses(array $statuses): void
    {
        self::setLocales($this->paths, $this->session, $statuses + ['en' => 'public', 'es' => 'hidden']);
    }

    /**
     * @param  array{en: string, es: string}  $statuses
     */
    private static function setLocales(Paths $paths, string $session, array $statuses): void
    {
        self::call($paths, $session, 'locales.update', ['locales' => [
            ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
            ['code' => 'en', 'name' => 'English', 'status' => $statuses['en']],
            ['code' => 'es', 'name' => 'Español', 'status' => $statuses['es']],
        ]]);
    }

    /**
     * Adds a field to a model and returns its ID.
     *
     * @param  array<string, mixed>  $field
     */
    public function addField(string $modelId, array $field): string
    {
        $id = json(self::call($this->paths, $this->session, 'fields.create', ['modelId' => $modelId] + $field), 'field.id');

        return is_string($id) ? $id : throw new LogicException('No field ID.');
    }

    /**
     * Creates a record and returns its ID; publishes it unless told not to.
     * With `$locales`, the record is written in those languages only.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>|null  $locales
     */
    public function record(string $modelId, array $values, bool $publish = true, ?array $locales = null): string
    {
        $input = ['modelId' => $modelId, 'values' => $values] + ($locales === null ? [] : ['locales' => $locales]);
        $created = operation($this->paths, $this->session, 'records.create', $input);
        $id = json($created, 'record.id');

        if (! is_string($id)) {
            throw new LogicException('records.create failed: ' . $created->getContent());
        }

        if ($publish) {
            $published = operation($this->paths, $this->session, 'records.publish', ['id' => $id]);

            if ($published->getStatusCode() !== 200) {
                throw new LogicException('records.publish failed: ' . $published->getContent());
            }
        }

        return $id;
    }

    /**
     * Creates a content token and returns its secret.
     */
    public function contentToken(bool $preview = false): string
    {
        $secret = json(operation($this->paths, $this->session, 'contentTokens.create', ['name' => 'Site', 'preview' => $preview]), 'secret');

        return is_string($secret) ? $secret : throw new LogicException('No content token.');
    }

    public function get(string $uri, ?string $token = null): Response
    {
        return request('GET', $uri, $this->paths->root, server: $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    }
}

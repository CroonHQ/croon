<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Schema\Model;
use JsonSerializable;

/**
 * A seeder this installation has not run, as checked against the schema
 * files: its model there (null when the files lack it), its values and
 * languages as they would be created (values of fields the model lacks and
 * of languages the project lacks left out), what to call the record, why
 * it cannot run (`problems`, each with a `code`), and what running it will
 * do differently from the file (`notes`). A seeder with problems keeps
 * the apply from starting (`seeder_invalid`).
 */
final readonly class PendingSeeder implements JsonSerializable
{
    /**
     * @param  array<string, mixed>  $values  stored values, by field ID
     * @param  list<string>|null  $locales
     * @param  list<array<string, mixed>>  $problems
     * @param  list<array<string, mixed>>  $notes
     */
    public function __construct(
        public Seeder $seeder,
        public ?Model $model,
        public array $values,
        public ?array $locales,
        public string $title,
        public array $problems,
        public array $notes,
    ) {}

    /**
     * @return array{id: string, file: string, model: array{id: string, apiKey: string, label: string}|null, title: string, status: string, problems: list<array<string, mixed>>, notes: list<array<string, mixed>>}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->seeder->id,
            'file' => $this->seeder->file,
            'model' => $this->model === null ? null : ['id' => $this->model->id, 'apiKey' => $this->model->apiKey, 'label' => $this->model->label],
            'title' => $this->title,
            'status' => $this->seeder->published ? 'published' : 'draft',
            'problems' => $this->problems,
            'notes' => $this->notes,
        ];
    }
}

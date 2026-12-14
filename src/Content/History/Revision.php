<?php

declare(strict_types=1);

namespace Croon\Content\History;

use Croon\Content\ChangeOrigin;
use Croon\Content\Record;
use Croon\Content\RecordStatus;
use Croon\Support\Timestamp;
use UnexpectedValueException;

/**
 * A record's draft as one write left it: its values (keyed by field ID, as
 * stored), its languages, and its status then, with what the write did,
 * what made it, and who: the person or token behind it, also when the
 * scheduler acted for them. Values are kept as they were: a field deleted
 * or converted since keeps its old value here, and restoring checks it
 * against the model as it is now.
 */
final readonly class Revision
{
    /**
     * @param  array<string, mixed>  $draft
     * @param  list<string>|null  $draftLocales  null when the record followed every language
     */
    public function __construct(
        public string $id,
        public string $recordId,
        public string $modelId,
        public RevisionAction $action,
        public ChangeOrigin $origin,
        public RecordStatus $status,
        public array $draft,
        public ?array $draftLocales,
        public ?string $actorId,
        public string $createdAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Revision row has no "%s".', $column));
        $draft = json_decode($text('draft'), true, 512, JSON_THROW_ON_ERROR);

        return new self(
            id: $text('id'),
            recordId: $text('record_id'),
            modelId: $text('model_id'),
            action: RevisionAction::tryFrom($text('action')) ?? RevisionAction::Saved,
            origin: ChangeOrigin::tryFrom($text('origin')) ?? ChangeOrigin::Edit,
            status: RecordStatus::tryFrom($text('status')) ?? RecordStatus::Draft,
            draft: is_array($draft) ? array_filter($draft, is_string(...), ARRAY_FILTER_USE_KEY) : [],
            draftLocales: Record::decodeLocales($row['draft_locales'] ?? null),
            actorId: is_string($row['actor_id'] ?? null) ? $row['actor_id'] : null,
            createdAt: $text('created_at'),
        );
    }

    /**
     * The revision as a record whose draft it is, for presenting and
     * checking its values as an editor's.
     */
    public function asDraftOf(Record $record): Record
    {
        return new Record($record->id, $record->modelId, $this->draft, null, $record->createdAt, $this->createdAt, null, $this->draftLocales);
    }

    /**
     * What lists show of it, without its values; `actor` as editors are
     * named (see `ActorNames`).
     *
     * @param  array{type: string, name: string|null}|null  $actor
     * @return array{id: string, action: string, origin: string, status: string, locales: list<string>|null, actor: array{type: string, name: string|null}|null, createdAt: string}
     */
    public function summary(?array $actor): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action->value,
            'origin' => $this->origin->value,
            'status' => $this->status->value,
            'locales' => $this->draftLocales,
            'actor' => $actor,
            'createdAt' => Timestamp::parse($this->createdAt)->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}

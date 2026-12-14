<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

use Croon\Content\ActorNames;

/**
 * Records' schedules as editors see them: on a record, each action with
 * who planned it, named as editors are (`ActorNames`: an API token's name
 * only for those who manage tokens); in a list, only when each one is due
 * and whether one failed.
 */
final readonly class SchedulePresenter
{
    public function __construct(
        private ScheduleRepository $schedules,
        private ActorNames $actors,
    ) {}

    /**
     * @return array{publish: array<string, mixed>|null, unpublish: array<string, mixed>|null}
     */
    public function forRecord(string $recordId, bool $tokenNames): array
    {
        $schedules = $this->schedules->forRecord($recordId);
        $names = $this->actors->find(array_values(array_map(static fn(Schedule $schedule): string => $schedule->actorId, $schedules)), $tokenNames);
        $present = static fn(?Schedule $schedule): ?array => $schedule?->toArray($names[$schedule->actorId] ?? null);

        return [
            'publish' => $present($schedules[ScheduleAction::Publish->value] ?? null),
            'unpublish' => $present($schedules[ScheduleAction::Unpublish->value] ?? null),
        ];
    }

    /**
     * By record ID, for the records that have a schedule: when each action
     * is due (null without one) and whether one failed.
     *
     * @param  list<string>  $recordIds
     * @return array<string, array{publishAt: string|null, unpublishAt: string|null, failed: bool}>
     */
    public function forList(array $recordIds): array
    {
        $listed = [];

        foreach ($this->schedules->forRecords($recordIds) as $recordId => $schedules) {
            $publish = isset($schedules[ScheduleAction::Publish->value]) ? $schedules[ScheduleAction::Publish->value]->toArray(null) : null;
            $unpublish = isset($schedules[ScheduleAction::Unpublish->value]) ? $schedules[ScheduleAction::Unpublish->value]->toArray(null) : null;
            $listed[$recordId] = [
                'publishAt' => $publish['at'] ?? null,
                'unpublishAt' => $unpublish['at'] ?? null,
                'failed' => ($publish['failedAt'] ?? null) !== null || ($unpublish['failedAt'] ?? null) !== null,
            ];
        }

        return $listed;
    }
}

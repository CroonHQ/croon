<?php

declare(strict_types=1);

namespace Croon\Deploys;

use Croon\Webhooks\Delivery;
use Croon\Webhooks\DeliveryStatus;

/**
 * A deploy's latest run: the delivery that called its build hook, or the
 * build the site reported, whichever is newer. Its status, when that
 * happened, who started it (`source`: Croon, or elsewhere for a build that
 * followed no run), a call's last status code and error, and a build's
 * reason.
 */
final readonly class DeployRun
{
    public function __construct(
        public DeployRunStatus $status,
        public string $at,
        public BuildSource $source,
        public ?int $statusCode,
        public ?string $error,
        public ?string $nextAttemptAt,
        public ?string $reason = null,
    ) {}

    public static function fromDelivery(Delivery $delivery): self
    {
        $status = match (true) {
            $delivery->status === DeliveryStatus::Succeeded => DeployRunStatus::Received,
            $delivery->status === DeliveryStatus::Failed, $delivery->error !== null => DeployRunStatus::Failed,
            default => DeployRunStatus::Sent,
        };
        $retrying = $delivery->status === DeliveryStatus::Pending && $delivery->attempts > 0;

        return new self(
            status: $status,
            at: $delivery->lastAttemptAt ?? $delivery->createdAt,
            source: BuildSource::Croon,
            statusCode: $delivery->statusCode,
            error: $delivery->error,
            nextAttemptAt: $retrying ? $delivery->dueAt : null,
        );
    }

    public static function fromBuild(DeployBuild $build): self
    {
        return new self(
            status: match ($build->status) {
                BuildStatus::Building => DeployRunStatus::Building,
                BuildStatus::Succeeded => DeployRunStatus::Deployed,
                BuildStatus::Failed => DeployRunStatus::BuildFailed,
            },
            at: $build->at(),
            source: $build->source,
            statusCode: null,
            error: null,
            nextAttemptAt: null,
            reason: $build->reason,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'at' => $this->at,
            'source' => $this->source->value,
            'statusCode' => $this->statusCode,
            'error' => $this->error,
            'nextAttemptAt' => $this->nextAttemptAt,
            'reason' => $this->reason,
        ];
    }
}

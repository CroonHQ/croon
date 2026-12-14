<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * What a webhook can be called for: changes to what sites see (a record's
 * published version), a new record (such as a form's submission), changes
 * to the content structure, and what a site's build reported to its
 * deploy.
 */
enum WebhookEvent: string
{
    /** A record was created, in any model: a draft, or a form's submission. */
    case RecordCreated = 'record.created';

    case RecordPublished = 'record.published';
    case RecordUnpublished = 'record.unpublished';

    /** A record that had a published version was deleted. */
    case RecordDeleted = 'record.deleted';

    /** A published record rewritten by a field conversion. */
    case RecordRewritten = 'record.rewritten';

    /** A record with a published version moved in its model's manual order. */
    case RecordMoved = 'record.moved';
    case SchemaChanged = 'schema.changed';

    /** A site's build reported to a deploy that it started. */
    case DeployStarted = 'deploy.started';

    /** A site's build reported to a deploy that it succeeded. */
    case DeploySucceeded = 'deploy.succeeded';

    /** A site's build reported to a deploy that it failed. */
    case DeployFailed = 'deploy.failed';

    /** Sent only by "Send test"; never chosen for a webhook. */
    case Test = 'webhook.test';

    /** Queued only by running a deploy; never chosen for a webhook. */
    case DeployRun = 'deploy.run';

    /**
     * The events a webhook may choose.
     *
     * @return list<self>
     */
    public static function selectable(): array
    {
        return [
            self::RecordCreated, self::RecordPublished, self::RecordUnpublished, self::RecordDeleted, self::RecordRewritten, self::RecordMoved, self::SchemaChanged,
            self::DeployStarted, self::DeploySucceeded, self::DeployFailed,
        ];
    }
}

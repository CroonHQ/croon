<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Content\ChangeOrigin;
use Croon\Content\Scheduling\ScheduleRunner;
use Croon\Operations\Catalog;
use Croon\Operations\Engine;
use Croon\Tests\Support\WebhookHarness;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * An ISO 8601 UTC time `$interval` from the harness's frozen now.
 */
function scheduledAt(WebhookHarness $harness, string $interval): string
{
    return $harness->clock->now()->modify($interval)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/**
 * Signs in a new person whose role gives these actions on the news model.
 *
 * @param  list<string>  $actions
 */
function schedulingRole(WebhookHarness $harness, array $actions, string $email): string
{
    $role = $harness->operation('roles.create', [
        'name' => 'Scheduling ' . $email,
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $harness->content->newsModel, 'actions' => $actions]], 'locales' => null],
    ]);
    createUser($harness->content->paths, jsonText($role, 'role.id'), $email);

    return signIn($harness->content->paths, $email);
}

/**
 * The errors `records.schedule` answers for a record and this input.
 *
 * @param  array<string, mixed>  $input
 */
function scheduleErrors(WebhookHarness $harness, string $id, array $input): mixed
{
    return json($harness->operation('records.schedule', ['id' => $id, ...$input]), 'errors');
}

function runSchedules(WebhookHarness $harness): ScheduleRunner
{
    return $harness->container()->scheduleRunner();
}

it('plans a publication and an unpublication, shows them, and cancels them', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $publishAt = scheduledAt($harness, '+1 hour');
    $unpublishAt = scheduledAt($harness, '+2 days');

    $planned = $harness->operation('records.schedule', ['id' => $id, 'publishAt' => $publishAt, 'unpublishAt' => $unpublishAt]);
    $record = $harness->operation('records.get', ['id' => $id]);
    $list = $harness->operation('records.list', ['modelId' => $harness->content->newsModel]);
    $scheduled = $harness->operation('records.scheduled');

    expect($planned->getStatusCode())->toBe(200)
        ->and(json($planned, 'schedule.publish'))->toBe(['action' => 'publish', 'at' => $publishAt, 'by' => ['type' => 'user', 'name' => 'Test Admin'], 'failedAt' => null, 'failure' => null])
        ->and(json($record, 'schedule.unpublish.at'))->toBe($unpublishAt)
        ->and(json($list, "schedules.{$id}"))->toBe(['publishAt' => $publishAt, 'unpublishAt' => $unpublishAt, 'failed' => false])
        ->and(json($scheduled, 'total'))->toBe(2)
        ->and(json($scheduled, 'schedules.0.recordId'))->toBe($id)
        ->and(json($scheduled, 'schedules.0.title'))->toBe('Hola')
        ->and(json($scheduled, 'schedules.0.action'))->toBe('publish');

    $moved = $harness->operation('records.schedule', ['id' => $id, 'unpublishAt' => null]);
    $cancelled = $harness->operation('records.unschedule', ['id' => $id]);

    expect(json($moved, 'schedule.unpublish'))->toBeNull()
        ->and(json($moved, 'schedule.publish.at'))->toBe($publishAt)
        ->and(json($cancelled, 'schedule'))->toBe(['publish' => null, 'unpublish' => null])
        ->and(json($harness->operation('records.list', ['modelId' => $harness->content->newsModel]), 'schedules'))->toBe([]);
});

it('checks the times planned', function (): void {
    $harness = WebhookHarness::create();
    $draft = $harness->news(publish: false);

    expect(scheduleErrors($harness, $draft, ['publishAt' => scheduledAt($harness, '-1 minute')]))->toBe(['publishAt' => 'past'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => 'tomorrow']))->toBe(['publishAt' => 'invalid'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => '2030-01-01T10:00:00']))->toBe(['publishAt' => 'invalid'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => '2099-02-30T10:00:00Z']))->toBe(['publishAt' => 'invalid'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => '2099-01-01T24:00Z']))->toBe(['publishAt' => 'invalid'])
        ->and(scheduleErrors($harness, $draft, []))->toBe(['publishAt' => 'required'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => scheduledAt($harness, '+1 day'), 'when' => 'soon']))->toBe(['when' => 'unknown'])
        ->and(scheduleErrors($harness, $draft, ['unpublishAt' => scheduledAt($harness, '+1 day')]))->toBe(['unpublishAt' => 'not_published'])
        ->and(scheduleErrors($harness, $draft, ['publishAt' => scheduledAt($harness, '+2 days'), 'unpublishAt' => scheduledAt($harness, '+1 day')]))->toBe(['unpublishAt' => 'before_publish']);

    $harness->operation('records.schedule', ['id' => $draft, 'publishAt' => scheduledAt($harness, '+1 day'), 'unpublishAt' => scheduledAt($harness, '+2 days')]);

    expect(scheduleErrors($harness, $draft, ['publishAt' => scheduledAt($harness, '+3 days')]))->toBe(['publishAt' => 'after_unpublish'])
        ->and(json($harness->operation('records.schedule', ['id' => $draft, 'publishAt' => '2099-01-01T12:00:00+02:00', 'unpublishAt' => null]), 'schedule.publish.at'))->toBe('2099-01-01T10:00:00Z');
});

it('lets only those who publish plan, and anyone who reads see the plan', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $editor = schedulingRole($harness, ['read', 'edit'], 'editor@example.com');
    $publisher = schedulingRole($harness, ['read', 'publish'], 'publisher@example.com');
    $at = scheduledAt($harness, '+1 hour');

    expect($harness->operation('records.schedule', ['id' => $id, 'publishAt' => $at], $editor)->getStatusCode())->toBe(403)
        ->and($harness->operation('records.schedule', ['id' => $id, 'publishAt' => $at], $publisher)->getStatusCode())->toBe(200)
        ->and(json($harness->operation('records.get', ['id' => $id], $editor), 'schedule.publish.at'))->toBe($at)
        ->and($harness->operation('records.unschedule', ['id' => $id], $editor)->getStatusCode())->toBe(403)
        ->and($harness->operation('scheduler.get', [], $publisher)->getStatusCode())->toBe(403);
});

it('publishes a due record once, as the person who planned it, with webhooks and history', function (): void {
    $harness = WebhookHarness::create();
    $harness->webhook(['debounceSeconds' => 0]);
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 hour')]);

    expect(runSchedules($harness)->run()->done)->toBe(0);

    $harness->clock->advance('PT2H');
    $report = runSchedules($harness)->run();
    $record = $harness->operation('records.get', ['id' => $id]);
    $revision = json($harness->operation('records.revisions', ['id' => $id]), 'revisions.0');
    $log = $harness->container()->operationLog()->latest(1)[0];

    expect($report->toArray())->toBe(['done' => 1, 'failed' => 0, 'retry' => 0])
        ->and(json($record, 'record.status'))->toBe('published')
        ->and(json($record, 'schedule.publish'))->toBeNull()
        ->and($revision)->toMatchArray(['action' => 'published', 'origin' => 'schedule', 'actor' => ['type' => 'user', 'name' => 'Test Admin']])
        ->and($log['operation'])->toBe('records.publish')
        ->and($log['actor'])->toMatchArray(['type' => 'scheduler', 'name' => 'Test Admin'])
        ->and($harness->deliver())->toBe(1)
        ->and(array_column($harness->sentEvents(), 'event'))->toBe(['record.published'])
        ->and(runSchedules($harness)->run()->done)->toBe(0);
});

it('unpublishes a due record', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news();
    $harness->operation('records.schedule', ['id' => $id, 'unpublishAt' => scheduledAt($harness, '+10 minutes')]);
    $harness->clock->advance('PT11M');

    expect(runSchedules($harness)->run()->done)->toBe(1)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.published'))->toBeNull();
});

it('never runs a schedule another runner holds, until its hold runs out', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $schedules = $harness->container()->schedules();
    $due = $schedules->due($harness->clock->now(), 10);
    $now = $harness->clock->now();

    expect($due)->toHaveCount(1)
        ->and($schedules->claim($due[0]->id, $now, $now->modify('+2 minutes')))->toBeTrue()
        ->and($schedules->claim($due[0]->id, $now, $now->modify('+2 minutes')))->toBeFalse()
        ->and(runSchedules($harness)->run()->done)->toBe(0)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('draft');

    $harness->clock->advance('PT3M');

    expect(runSchedules($harness)->run()->done)->toBe(1);
});

it('keeps a record unpublished when publishing it is refused, and says why', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.update', ['id' => $id, 'version' => versionOf($harness->content->paths, $id), 'values' => ['title' => ['en' => null]]]);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');

    $report = runSchedules($harness)->run();
    $record = $harness->operation('records.get', ['id' => $id]);
    $log = $harness->container()->operationLog()->latest(1)[0];

    expect($report->failed)->toBe(1)
        ->and(json($record, 'record.status'))->toBe('draft')
        ->and(json($record, 'schedule.publish.failure'))->toBe(['reason' => 'invalid', 'errors' => ['title.en' => 'required']])
        ->and(json($record, 'schedule.publish.failedAt'))->toBeString()
        ->and(json($harness->operation('records.list', ['modelId' => $harness->content->newsModel]), "schedules.{$id}.failed"))->toBeTrue()
        ->and($log['outcome'])->toBe('rejected')
        ->and($log['actor'])->toMatchArray(['type' => 'scheduler'])
        ->and(runSchedules($harness)->run()->failed)->toBe(0);

    // Planning it again clears the failure.
    $replanned = $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 hour')]);

    expect(json($replanned, 'schedule.publish.failure'))->toBeNull();
});

it('fails a schedule whose planner is no longer active', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $publisher = schedulingRole($harness, ['read', 'publish'], 'publisher@example.com');
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')], $publisher);
    $user = $harness->container()->users()->findByEmail('publisher@example.com') ?? throw new LogicException('No user.');
    $harness->operation('users.deactivate', ['id' => $user->id]);
    $harness->clock->advance('PT2M');

    expect(runSchedules($harness)->run()->failed)->toBe(1)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish.failure.reason'))->toBe('planner_inactive');
});

it('keeps running the publications a suspended person planned', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $publisher = schedulingRole($harness, ['read', 'publish'], 'publisher@example.com');
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')], $publisher);
    testTeam(false);
    $harness->clock->advance('PT2M');

    expect($harness->operation('me.get', session: $publisher)->getStatusCode())->toBe(401)
        ->and(runSchedules($harness)->run()->failed)->toBe(0)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('published');
});

it('hands the planned publications of a deleted person to whoever takes them over', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $publisher = schedulingRole($harness, ['read', 'publish'], 'publisher@example.com');
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')], $publisher);
    $user = $harness->container()->users()->findByEmail('publisher@example.com') ?? throw new LogicException('No user.');
    $admin = jsonText($harness->operation('me.get'), 'id');

    expect(json($harness->operation('users.list'), 'users.1'))->toMatchArray(['id' => $user->id, 'schedules' => 1]);

    $harness->operation('users.delete', ['id' => $user->id, 'transferTo' => $admin]);
    $harness->clock->advance('PT2M');

    expect(runSchedules($harness)->run()->failed)->toBe(0)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('published');
});

it('runs from requests at most once a minute, and not while another request runs it', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $trigger = $harness->container()->scheduleTrigger();
    $lock = fopen($harness->content->paths->storage('scheduler-run.lock'), 'c');
    assert($lock !== false);
    flock($lock, LOCK_EX);

    expect($trigger->whenDue())->toBeNull()
        ->and($trigger->now())->toBeNull();

    fclose($lock);

    expect($trigger->whenDue()?->done)->toBe(1)
        ->and($trigger->whenDue())->toBeNull()
        ->and($trigger->lastRun()?->getTimestamp())->toBe($harness->clock->now()->getTimestamp());

    $harness->clock->advance('PT61S');

    expect($trigger->whenDue()?->done)->toBe(0);
});

it('runs due schedules after an admin API request', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');

    $harness->operation('me.get', terminate: true);

    expect(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('published');
});

it('runs due schedules from its address, with the key admins see', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $scheduler = $harness->operation('scheduler.get');
    $path = jsonText($scheduler, 'path');
    $call = static fn(string $uri): Symfony\Component\HttpFoundation\Response => (new Application($harness->container()))->handle(Request::create($uri, 'GET'));

    expect(json($scheduler, 'overdue'))->toBe(1)
        ->and($call('/api/scheduler/' . str_repeat('0', 40))->getStatusCode())->toBe(404);

    $run = $call($path);

    expect($run->getStatusCode())->toBe(200)
        ->and(body($run))->toBe(['ran' => true, 'done' => 1, 'failed' => 0, 'retry' => 0])
        ->and($run->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('published')
        ->and(json($harness->operation('scheduler.get'), 'overdue'))->toBe(0)
        ->and(json($harness->operation('scheduler.get'), 'lastRunAt'))->toBeString();
});

it('drops the schedules of a deleted record', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 hour')]);
    $harness->operation('records.delete', ['id' => $id]);

    expect(json($harness->operation('records.scheduled'), 'total'))->toBe(0);
});

it('fails a schedule whose planner no longer reads the record, instead of dropping it', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $role = $harness->operation('roles.create', [
        'name' => 'News publishers',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $harness->content->newsModel, 'actions' => ['read', 'publish']]], 'locales' => null],
    ]);
    $roleId = jsonText($role, 'role.id');
    createUser($harness->content->paths, $roleId, 'publisher@example.com');
    $publisher = signIn($harness->content->paths, 'publisher@example.com');
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')], $publisher);
    $harness->operation('roles.update', [
        'id' => $roleId,
        'name' => 'News publishers',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $harness->content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]);
    $harness->clock->advance('PT2M');

    expect(runSchedules($harness)->run()->failed)->toBe(1)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish.failure.reason'))->toBe('forbidden')
        ->and(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('draft');
});

it('tries a schedule an unexpected error stopped once more, then fails it', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $container = $harness->container();
    // An engine without the publishing operations fails in an unexpected way.
    $broken = new ScheduleRunner(
        $container->schedules(),
        $container->records(),
        new Engine(new Catalog([]), $container->connection(), $container->operationLog(), $harness->clock, $container->destructiveGate(), $container->publicHttp()),
        $container->authenticator(),
        $harness->clock,
        new NullLogger(),
    );

    expect($broken->run()->retry)->toBe(1)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish.failure'))->toBeNull()
        ->and($broken->run()->failed)->toBe(1)
        ->and(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish.failure.reason'))->toBe('failed');
});

it('ends a planned change done by hand, and keeps the opposite one', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news();
    $harness->operation('records.schedule', ['id' => $id, 'unpublishAt' => scheduledAt($harness, '+1 day')]);
    $harness->operation('records.publish', ['id' => $id]);

    expect(json($harness->operation('records.get', ['id' => $id]), 'schedule.unpublish'))->not->toBeNull();

    $harness->operation('records.unpublish', ['id' => $id]);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 hour')]);

    expect(json($harness->operation('records.get', ['id' => $id]), 'schedule.unpublish'))->toBeNull()
        ->and(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish'))->not->toBeNull();

    $harness->operation('records.publish', ['id' => $id]);

    expect(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish'))->toBeNull();
});

it('keeps a time planned again while a runner carries out the earlier one', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $container = $harness->container();
    $now = $harness->clock->now();
    $due = $container->schedules()->due($now, 1)[0];
    $container->schedules()->claim($due->id, $now, $now->modify('+2 minutes'));
    $later = scheduledAt($harness, '+1 day');
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => $later]);

    $schema = $container->liveSchema()->load();
    $model = $schema->model($harness->content->newsModel) ?? throw new LogicException('No model.');
    $record = $container->records()->find($id) ?? throw new LogicException('No record.');
    $container->records()->withOrigin(ChangeOrigin::Schedule)->publish($record, $model, $schema, $due->actorId);

    expect(json($harness->operation('records.get', ['id' => $id]), 'schedule.publish.at'))->toBe($later);
});

it('delivers what a scheduled publication queues at the end of a call to its address', function (): void {
    $harness = WebhookHarness::create();
    $harness->webhook(['debounceSeconds' => 0]);
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $application = new Application($harness->container());
    $request = Request::create(jsonText($harness->operation('scheduler.get'), 'path'), 'GET');

    $application->handle($request);
    $application->terminate($request);

    expect(array_column($harness->sentEvents(), 'event'))->toBe(['record.published']);
});

it('leaves schedules to other requests after a Content API read where the response cannot be finished first', function (): void {
    $harness = WebhookHarness::create();
    $id = $harness->news(publish: false);
    $harness->operation('records.schedule', ['id' => $id, 'publishAt' => scheduledAt($harness, '+1 minute')]);
    $harness->clock->advance('PT2M');
    $application = new Application($harness->container());
    $request = Request::create('/api/content', 'GET');

    $application->handle($request);
    $application->terminate($request);

    expect(json($harness->operation('records.get', ['id' => $id]), 'record.status'))->toBe('draft');
});

<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Container;
use DateTimeImmutable;
use LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The content fixture with webhooks that never leave the test: requests go
 * to a fake transport, host names to a fake resolver, and time is frozen at
 * the start of the test until the test moves it.
 */
final readonly class WebhookHarness
{
    private function __construct(
        public ContentFixture $content,
        public FrozenClock $clock,
        public FakeWebhookTransport $transport,
        public FakeHostResolver $resolver,
    ) {}

    public static function create(): self
    {
        return new self(ContentFixture::create(), new FrozenClock(new DateTimeImmutable('now')), new FakeWebhookTransport(), new FakeHostResolver());
    }

    /**
     * A container for one request, as `index.php` makes one per request.
     */
    public function container(): Container
    {
        return new Container($this->content->paths, $this->clock, webhookTransport: $this->transport, hostResolver: $this->resolver, packages: testContainerPackages());
    }

    /**
     * Runs an operation as the fixture's admin, or as `$session`; with
     * `$terminate`, also does the work after the response.
     *
     * @param  array<string, mixed>  $input
     */
    public function operation(string $name, array $input = [], ?string $session = null, bool $terminate = false): Response
    {
        $application = new Application($this->container());
        $request = Request::create('/api/admin/' . $name, 'POST', cookies: [Authenticator::SESSION_COOKIE => $session ?? $this->content->session], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->headers->set('Content-Type', 'application/json');
        $response = $application->handle($request);

        if ($terminate) {
            $application->terminate($request);
        }

        return $response;
    }

    /**
     * Creates a webhook and returns its ID.
     *
     * @param  array<string, mixed>  $input
     */
    public function webhook(array $input = []): string
    {
        $response = $this->operation('webhooks.create', $input + ['name' => 'Build', 'url' => 'https://hooks.example.com/build', 'events' => ['record.published', 'record.unpublished', 'record.deleted']]);
        $id = json($response, 'webhook.id');

        return is_string($id) ? $id : throw new LogicException('webhooks.create failed: ' . $response->getContent());
    }

    /**
     * Creates a news record and returns its ID, published unless told not to.
     */
    public function news(string $title = 'Hola', bool $publish = true): string
    {
        $created = $this->operation('records.create', ['modelId' => $this->content->newsModel, 'values' => ['title' => ['ca' => $title, 'en' => $title]], 'publish' => $publish]);
        $id = json($created, 'record.id');

        return is_string($id) ? $id : throw new LogicException('records.create failed: ' . $created->getContent());
    }

    /**
     * Sends the deliveries that are due, as requests do after their response.
     */
    public function deliver(): int
    {
        return $this->container()->webhookSender()->deliverDue(20, 5);
    }

    /**
     * The latest deliveries, newest first, as `webhooks.deliveries` lists them.
     *
     * @return list<array<mixed>>
     */
    public function deliveries(): array
    {
        $deliveries = json($this->operation('webhooks.deliveries'), 'deliveries');

        return is_array($deliveries) ? array_values(array_filter($deliveries, is_array(...))) : [];
    }

    /**
     * IDs of the latest deliveries, newest first.
     *
     * @return list<string>
     */
    public function deliveryIds(): array
    {
        return array_values(array_filter(array_column($this->deliveries(), 'id'), is_string(...)));
    }

    /**
     * The events of the request the transport got at `$index`.
     *
     * @return list<array<mixed>>
     */
    public function sentEvents(int $index = 0): array
    {
        $body = json_decode($this->transport->requests[$index]['body'] ?? '', true);
        $events = is_array($body) && is_array($body['events'] ?? null) ? $body['events'] : [];

        return array_values(array_filter($events, is_array(...)));
    }
}

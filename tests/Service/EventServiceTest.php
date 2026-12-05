<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\EventType;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\RoutableException;
use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Requester;
use Routable\Resource\Event;
use Routable\Resource\WebhookDelivery;
use Routable\RoutableClient;
use Routable\Service\EventService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class EventServiceTest extends ApiTestCase
{
    private EventService $events;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->events = new EventService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testRetrieve(): void
    {
        $data = Fixture::json('webhook/payment_succeeded');
        $this->http->queueJson(200, $data);

        $event = $this->events->retrieve('evt_0123456789abcdefABCD');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/events/evt_0123456789abcdefABCD', self::pathOf($request->url));
        self::assertInstanceOf(Event::class, $event);
        self::assertSame('payment.succeeded', $event->type);
        self::assertSame('payment', $event->dataObjectType());
        self::assertSame($data, $event->raw);
    }

    /**
     * An event more than 30 days old keeps its id, type and time, but its object is no longer kept: `data.object` is null.
     */
    public function testRetrieveAnEventWhoseObjectIsNoLongerKept(): void
    {
        $this->http->queueJson(200, Fixture::with('webhook/payment_succeeded', ['data' => ['object' => null]]));

        $event = $this->events->retrieve('evt_0123456789abcdefABCD');

        self::assertSame('payment.succeeded', $event->type);
        self::assertNull($event->dataObject);
        self::assertNull($event->dataObjectType());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function listFilters(): iterable
    {
        yield 'no filters' => [[], '/events'];
        yield 'enum type, object and dates' => [
            [
                'type' => EventType::PaymentSucceeded,
                'object_id' => 'pay_0123456789abcdefABCD',
                'from' => new \DateTimeImmutable('2026-10-01T00:00:00+02:00'),
                'to' => '2026-10-11T00:00:00Z',
                'limit' => 50,
            ],
            '/events?type=payment.succeeded&object_id=pay_0123456789abcdefABCD&from=2026-09-30T22%3A00%3A00Z&to=2026-10-11T00%3A00%3A00Z&limit=50',
        ];
        yield 'string type and cursor' => [
            ['type' => 'customer.card_saved', 'starting_after' => 'evt_0123456789abcdefABCD'],
            '/events?type=customer.card_saved&starting_after=evt_0123456789abcdefABCD',
        ];
        yield 'nulls dropped' => [['type' => null, 'object_id' => null, 'limit' => 5], '/events?limit=5'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('listFilters')]
    public function testListSendsTheFilters(array $params, string $expectedPath): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('webhook/payment_succeeded')], false));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $page = $this->events->list($params);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame($expectedPath, self::pathOf($request->url));
        self::assertCount(1, $page);
        self::assertSame('evt_0123456789abcdefABCD', $page->data[0]->id);
    }

    public function testListPagesByEventId(): void
    {
        $first = Fixture::json('webhook/payment_succeeded');
        $second = Fixture::with('webhook/payment_succeeded', ['id' => 'evt_0lder00000000000000', 'type' => 'payment.created']);
        $this->http->queueJson(200, Fixture::page([$first], true));
        $this->http->queueJson(200, Fixture::page([$second], false));

        $ids = array_map(static fn(Event $e) => $e->id, iterator_to_array($this->events->list(['limit' => 1])->autoPaging(), false));

        self::assertSame(['evt_0123456789abcdefABCD', 'evt_0lder00000000000000'], $ids);
        self::assertSame('/events?starting_after=evt_0123456789abcdefABCD&limit=1', self::pathOf($this->http->lastRequest()->url));
    }

    public function testListDeliveries(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('webhook_delivery'), Fixture::with('webhook_delivery', ['id' => 'whd_0ther0000000000000', 'endpoint' => 'we_2Lm9nQ4rS7tV1wXz'])], false));

        $page = $this->events->listDeliveries('evt_0123456789abcdefABCD');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/events/evt_0123456789abcdefABCD/deliveries', self::pathOf($request->url));
        self::assertFalse($page->hasMore);
        self::assertSame(['we_8Kd3mP7qR2sT5vXy', 'we_2Lm9nQ4rS7tV1wXz'], array_map(static fn(WebhookDelivery $d) => $d->endpoint, $page->data));
    }

    /**
     * @return iterable<string, array{\Closure(EventService): mixed, array<mixed>, string|null}>
     */
    public static function malformedEvents(): iterable
    {
        $bad = Fixture::with('webhook/payment_succeeded', [], ['livemode']);

        yield 'retrieve' => [static fn(EventService $s) => $s->retrieve('evt_0123456789abcdefABCD'), $bad, null];
        yield 'list' => [static fn(EventService $s) => $s->list(), Fixture::page([Fixture::json('webhook/payment_succeeded'), $bad], false), 'data[1]'];
    }

    /**
     * An unreadable event is the SDK's own UnexpectedValueException, like every other resource's.
     *
     * @param \Closure(EventService): mixed $call
     * @param array<mixed>                  $body
     */
    #[DataProvider('malformedEvents')]
    public function testMalformedEventIsAnUnexpectedValue(\Closure $call, array $body, ?string $field): void
    {
        $this->http->queueJson(200, $body);

        try {
            $call($this->events);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertInstanceOf(RoutableException::class, $e);
            self::assertSame($field, $e->field);
            self::assertStringContainsString('"livemode"', $e->getMessage());
            self::assertInstanceOf(\UnexpectedValueException::class, $e->getPrevious());
        }
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('webhook/payment_succeeded'));
        $this->http->queueJson(200, Fixture::page([], false));

        $this->events->retrieve('evt_1/../x?y#z');
        $this->events->listDeliveries('evt 1');

        self::assertSame('/events/evt_1%2F..%2Fx%3Fy%23z', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/events/evt%201/deliveries', self::pathOf($this->http->requests[1]->url));
    }

    /**
     * @return iterable<string, array{\Closure(EventService): mixed}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(EventService $s) => $s->retrieve('')];
        yield 'listDeliveries' => [static fn(EventService $s) => $s->listDeliveries(' ')];
    }

    /**
     * @param \Closure(EventService): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->events);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

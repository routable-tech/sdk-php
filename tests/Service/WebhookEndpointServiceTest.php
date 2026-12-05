<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\EventType;
use Routable\Enum\WebhookDeliveryStatus;
use Routable\Enum\WebhookEndpointStatus;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Http\Response;
use Routable\Internal\Requester;
use Routable\Resource\WebhookDelivery;
use Routable\Resource\WebhookEndpoint;
use Routable\RoutableClient;
use Routable\Service\WebhookEndpointService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class WebhookEndpointServiceTest extends ApiTestCase
{
    private WebhookEndpointService $endpoints;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->endpoints = new WebhookEndpointService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function creates(): iterable
    {
        yield 'event type enums and a description' => [
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => [EventType::PaymentSucceeded, EventType::PaymentFailed, EventType::RefundSucceeded], 'description' => 'Order fulfilment'],
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['payment.succeeded', 'payment.failed', 'refund.succeeded'], 'description' => 'Order fulfilment'],
        ];
        yield 'every event' => [
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['*']],
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['*']],
        ];
        yield 'mixed enums and strings' => [
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['customer.created', EventType::CustomerCardSaved]],
            ['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['customer.created', 'customer.card_saved']],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $expectedBody
     */
    #[DataProvider('creates')]
    public function testCreate(array $params, array $expectedBody): void
    {
        $this->http->queueJson(201, Fixture::json('webhook_endpoint_created'));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $endpoint = $this->endpoints->create($params, 'endpoint-create-1');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/webhook-endpoints', self::pathOf($request->url));
        self::assertSame('endpoint-create-1', $request->header('Idempotency-Key'));
        self::assertSame($expectedBody, $this->http->lastJsonBody());
        self::assertStringContainsString('"url":"https://shop.example.com/webhooks/routable"', (string) $request->body, 'slashes unescaped');
        self::assertInstanceOf(WebhookEndpoint::class, $endpoint);
        self::assertSame('whsec_SuperSecretSigningKey0123456789', $endpoint->secret);
    }

    public function testCreateMakesAnIdempotencyKeyWhenNoneIsGiven(): void
    {
        $this->http->queueJson(201, Fixture::json('webhook_endpoint_created'));

        $this->endpoints->create(['url' => 'https://shop.example.com/webhooks/routable', 'enabled_events' => ['*']]);

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    public function testCreateRejectedByTheApi(): void
    {
        $this->http->queueError(400, 'invalid_request_error', 'invalid_request', 'url');

        try {
            $this->endpoints->create(['url' => 'http://localhost/hook', 'enabled_events' => ['*']]);
            self::fail('Expected an InvalidRequestException.');
        } catch (InvalidRequestException $e) {
            self::assertSame('url', $e->param);
        }
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('webhook_endpoint'), Fixture::with('webhook_endpoint_created', [], ['secret'])], false));

        $page = $this->endpoints->list();

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/webhook-endpoints', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertFalse($page->hasMore);
        self::assertSame(['we_2Lm9nQ4rS7tV1wXz', 'we_8Kd3mP7qR2sT5vXy'], array_map(static fn(WebhookEndpoint $e) => $e->id, $page->data));
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('webhook_endpoint'));

        $endpoint = $this->endpoints->retrieve('we_2Lm9nQ4rS7tV1wXz');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/webhook-endpoints/we_2Lm9nQ4rS7tV1wXz', self::pathOf($request->url));
        self::assertSame('we_2Lm9nQ4rS7tV1wXz', $endpoint->id);
        self::assertNull($endpoint->secret);
    }

    public function testRetrieveUnknown(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->endpoints->retrieve('we_doesNotExist0000');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function updates(): iterable
    {
        yield 'disable with the enum' => [['status' => WebhookEndpointStatus::Disabled], ['status' => 'disabled']];
        yield 'enable with a string' => [['status' => 'enabled'], ['status' => 'enabled']];
        yield 'url only' => [['url' => 'https://shop.example.com/v2/hooks'], ['url' => 'https://shop.example.com/v2/hooks']];
        yield 'events and description' => [
            ['enabled_events' => [EventType::PaymentCaptured, 'payment.canceled'], 'description' => ''],
            ['enabled_events' => ['payment.captured', 'payment.canceled'], 'description' => ''],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $expectedBody
     */
    #[DataProvider('updates')]
    public function testUpdate(array $params, array $expectedBody): void
    {
        $this->http->queueJson(200, Fixture::json('webhook_endpoint'));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $endpoint = $this->endpoints->update('we_2Lm9nQ4rS7tV1wXz', $params);

        $request = $this->http->lastRequest();
        self::assertSame('PATCH', $request->method);
        self::assertSame('/webhook-endpoints/we_2Lm9nQ4rS7tV1wXz', self::pathOf($request->url));
        self::assertNull($request->header('Idempotency-Key'), 'only POSTs carry a key');
        self::assertSame($expectedBody, $this->http->lastJsonBody());
        self::assertSame(WebhookEndpointStatus::Disabled, $endpoint->status);
    }

    public function testDelete(): void
    {
        $this->http->queue(new Response(204, ['Request-Id' => 'req_fake000000000000000000000'], ''));

        $this->endpoints->delete('we_2Lm9nQ4rS7tV1wXz');

        $request = $this->http->lastRequest();
        self::assertSame('DELETE', $request->method);
        self::assertSame('/webhook-endpoints/we_2Lm9nQ4rS7tV1wXz', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertSame(0, $this->http->pending());
    }

    public function testRollSecret(): void
    {
        $this->http->queueJson(200, Fixture::with('webhook_endpoint_created', ['secret' => 'whsec_RolledNewSigningKey9876543210']));

        $endpoint = $this->endpoints->rollSecret('we_8Kd3mP7qR2sT5vXy', 'roll-2026-10-11');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/webhook-endpoints/we_8Kd3mP7qR2sT5vXy/roll-secret', self::pathOf($request->url));
        self::assertSame('roll-2026-10-11', $request->header('Idempotency-Key'));
        self::assertNull($request->body);
        self::assertSame('whsec_RolledNewSigningKey9876543210', $endpoint->secret);
    }

    public function testListDeliveries(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('webhook_delivery')], true));
        $this->http->queueJson(200, Fixture::page([Fixture::with('webhook_delivery', ['id' => 'whd_0lder0000000000000', 'status' => 'failed'])], false));

        $page = $this->endpoints->listDeliveries('we_8Kd3mP7qR2sT5vXy', [
            'status' => WebhookDeliveryStatus::Failed,
            'type' => EventType::PaymentSucceeded,
            'limit' => 1,
        ]);

        self::assertSame('/webhook-endpoints/we_8Kd3mP7qR2sT5vXy/deliveries?status=failed&type=payment.succeeded&limit=1', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->hasMore);
        self::assertInstanceOf(WebhookDelivery::class, $page->data[0]);

        $ids = array_map(static fn(WebhookDelivery $d) => $d->id, iterator_to_array($page->autoPaging(), false));
        self::assertSame(['whd_5Gh2jK8lM3nP6qRs', 'whd_0lder0000000000000'], $ids);
        self::assertSame(
            '/webhook-endpoints/we_8Kd3mP7qR2sT5vXy/deliveries?starting_after=whd_5Gh2jK8lM3nP6qRs&status=failed&type=payment.succeeded&limit=1',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testListDeliveriesWithStringFilters(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $this->endpoints->listDeliveries('we_8Kd3mP7qR2sT5vXy', ['status' => 'retrying', 'type' => 'refund.failed', 'starting_after' => 'whd_5Gh2jK8lM3nP6qRs']);

        self::assertSame(
            '/webhook-endpoints/we_8Kd3mP7qR2sT5vXy/deliveries?status=retrying&type=refund.failed&starting_after=whd_5Gh2jK8lM3nP6qRs',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('webhook_endpoint'));
        $this->http->queueJson(200, Fixture::page([], false));

        $this->endpoints->retrieve('we_1/../../events?x=1#y');
        $this->endpoints->listDeliveries('we 1');

        self::assertSame('/webhook-endpoints/we_1%2F..%2F..%2Fevents%3Fx%3D1%23y', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/webhook-endpoints/we%201/deliveries', self::pathOf($this->http->requests[1]->url));
    }

    /**
     * @return iterable<string, array{\Closure(WebhookEndpointService): mixed}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(WebhookEndpointService $s) => $s->retrieve('')];
        yield 'update' => [static fn(WebhookEndpointService $s) => $s->update(' ', ['status' => 'disabled'])];
        yield 'delete' => [static fn(WebhookEndpointService $s) => $s->delete('')];
        yield 'rollSecret' => [static fn(WebhookEndpointService $s) => $s->rollSecret('')];
        yield 'listDeliveries' => [static fn(WebhookEndpointService $s) => $s->listDeliveries('')];
    }

    /**
     * @param \Closure(WebhookEndpointService): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->endpoints);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

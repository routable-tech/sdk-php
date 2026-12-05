<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\RefundReason;
use Routable\Enum\RefundStatus;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\NotFoundException;
use Routable\Internal\Requester;
use Routable\Resource\Refund;
use Routable\RoutableClient;
use Routable\Service\RefundService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class RefundServiceTest extends ApiTestCase
{
    private RefundService $refunds;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->refunds = new RefundService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function creates(): iterable
    {
        yield 'partial with enum reason and metadata' => [
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv', 'amount' => 1000, 'reason' => RefundReason::RequestedByCustomer, 'metadata' => ['ticket' => 'SUP-481']],
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv', 'amount' => 1000, 'reason' => 'requested_by_customer', 'metadata' => ['ticket' => 'SUP-481']],
        ];
        yield 'string reason' => [
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv', 'reason' => 'duplicate'],
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv', 'reason' => 'duplicate'],
        ];
        yield 'full remaining amount' => [
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv'],
            ['payment_id' => 'pay_9xK2mN4pQ7rS1tUv'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $expectedBody
     */
    #[DataProvider('creates')]
    public function testCreate(array $params, array $expectedBody): void
    {
        $this->http->queueJson(202, Fixture::with('refund_full', ['status' => 'pending'], ['failure_code']));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $refund = $this->refunds->create($params, 'refund-order-1001');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/refunds', self::pathOf($request->url));
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('refund-order-1001', $request->header('Idempotency-Key'));
        self::assertSame($expectedBody, $this->http->lastJsonBody());

        self::assertInstanceOf(Refund::class, $refund);
        self::assertSame('re_5Tg8hJ2kL9mN3pQr', $refund->id);
        self::assertSame(RefundStatus::Pending, $refund->status);
    }

    public function testCreateWithoutAKeyMakesOne(): void
    {
        $this->http->queueJson(202, Fixture::json('refund_minimal'));

        $this->refunds->create(['payment_id' => 'pay_Min1mal000000000']);

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    public function testCreateOnAnUnknownPayment(): void
    {
        $this->http->queueJson(404, ['error' => ['type' => 'not_found_error', 'code' => 'resource_missing', 'message' => 'No such payment.', 'param' => 'payment_id']]);

        try {
            $this->refunds->create(['payment_id' => 'pay_nope0000000000']);
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException $e) {
            self::assertSame('payment_id', $e->param);
        }
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('refund_full'));

        $refund = $this->refunds->retrieve('re_5Tg8hJ2kL9mN3pQr');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/refunds/re_5Tg8hJ2kL9mN3pQr', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
        self::assertSame('re_5Tg8hJ2kL9mN3pQr', $refund->id);
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('refund_full'), Fixture::json('refund_minimal')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->refunds->list(['limit' => 2, 'payment_id' => 'pay_9xK2mN4pQ7rS1tUv']);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/refunds?limit=2&payment_id=pay_9xK2mN4pQ7rS1tUv', self::pathOf($request->url));
        self::assertCount(2, $page);
        self::assertTrue($page->hasMore);
        self::assertSame(['re_5Tg8hJ2kL9mN3pQr', 're_Min1mal000000000'], array_map(static fn(Refund $r) => $r->id, $page->data));

        $ids = array_map(static fn(Refund $r) => $r->id, iterator_to_array($page->autoPaging(), false));
        self::assertSame(['re_5Tg8hJ2kL9mN3pQr', 're_Min1mal000000000'], $ids);
        self::assertSame(
            '/refunds?starting_after=re_Min1mal000000000&limit=2&payment_id=pay_9xK2mN4pQ7rS1tUv',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->refunds->list();

        self::assertSame('/refunds', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->isEmpty());
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('refund_minimal'));

        $this->refunds->retrieve('re_1/../payments?x=1#y');

        self::assertSame('/refunds/re_1%2F..%2Fpayments%3Fx%3D1%23y', self::pathOf($this->http->lastRequest()->url));
    }

    public function testEmptyIdIsRefusedBeforeSending(): void
    {
        try {
            $this->refunds->retrieve(' ');
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }

    public function testMalformedIdempotencyKeyIsRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            $this->refunds->create(['payment_id' => 'pay_9xK2mN4pQ7rS1tUv'], 'short');
        } finally {
            self::assertSame([], $this->http->requests);
        }
    }
}

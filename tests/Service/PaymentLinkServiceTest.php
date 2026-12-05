<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\PaymentLinkStatus;
use Routable\Exception\ApiException;
use Routable\Exception\ConflictException;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\PermissionException;
use Routable\Internal\Requester;
use Routable\Resource\PaymentLink;
use Routable\Resource\PaymentLinkPayment;
use Routable\RoutableClient;
use Routable\Service\PaymentLinkService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class PaymentLinkServiceTest extends ApiTestCase
{
    private PaymentLinkService $links;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->links = new PaymentLinkService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function creates(): iterable
    {
        yield 'amount and currency only' => [
            ['amount' => 4999, 'currency' => 'EUR'],
            ['amount' => 4999, 'currency' => 'EUR'],
        ];
        yield 'every field' => [
            [
                'amount' => 4999,
                'currency' => 'EUR',
                'description' => 'Invoice INV-1001',
                'reusable' => true,
                'expires_in' => 86400,
                'routing_profile' => 'rp_7Hj2kL9mN3pQ4rSt',
                'checkout_brand' => 'cb_3Fg6hJ1kL8mN2pQr',
            ],
            [
                'amount' => 4999,
                'currency' => 'EUR',
                'description' => 'Invoice INV-1001',
                'reusable' => true,
                'expires_in' => 86400,
                'routing_profile' => 'rp_7Hj2kL9mN3pQ4rSt',
                'checkout_brand' => 'cb_3Fg6hJ1kL8mN2pQr',
            ],
        ];
        yield 'single use, sent as false' => [
            ['amount' => 1500, 'currency' => 'USD', 'reusable' => false],
            ['amount' => 1500, 'currency' => 'USD', 'reusable' => false],
        ];
        yield 'never expires, sent as false' => [
            ['amount' => 1500, 'currency' => 'USD', 'expires' => false],
            ['amount' => 1500, 'currency' => 'USD', 'expires' => false],
        ];
        yield 'never expires, reusable' => [
            ['amount' => 1500, 'currency' => 'USD', 'reusable' => true, 'expires' => false],
            ['amount' => 1500, 'currency' => 'USD', 'reusable' => true, 'expires' => false],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $expectedBody
     */
    #[DataProvider('creates')]
    public function testCreate(array $params, array $expectedBody): void
    {
        $this->http->queueJson(201, Fixture::json('payment_link'));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $link = $this->links->create($params, 'link-invoice-1001');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/payment-links', self::pathOf($request->url));
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('link-invoice-1001', $request->header('Idempotency-Key'));
        self::assertSame($expectedBody, $this->http->lastJsonBody());

        self::assertInstanceOf(PaymentLink::class, $link);
        self::assertSame('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', $link->id);
        self::assertSame(PaymentLinkStatus::Active, $link->status);
    }

    public function testCreateWithoutAKeyMakesOne(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_link'));

        $this->links->create(['amount' => 4999, 'currency' => 'EUR']);

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    /**
     * @return iterable<string, array{int, string, string, string|null, class-string<ApiException>}>
     */
    public static function createErrors(): iterable
    {
        yield '422 invalid_expires_in' => [422, 'invalid_request_error', 'invalid_expires_in', 'expires_in', InvalidRequestException::class];
        yield '422 invalid_amount' => [422, 'invalid_request_error', 'invalid_amount', 'amount', InvalidRequestException::class];
        yield '404 unknown routing_profile' => [404, 'invalid_request_error', 'resource_missing', 'routing_profile', NotFoundException::class];
        yield '404 unknown checkout_brand' => [404, 'not_found_error', 'resource_missing', 'checkout_brand', NotFoundException::class];
        yield '403 feature not on the plan' => [403, 'permission_error', 'feature_not_available', null, PermissionException::class];
    }

    /**
     * @param class-string<ApiException> $exception
     */
    #[DataProvider('createErrors')]
    public function testCreateErrors(int $status, string $type, string $code, ?string $param, string $exception): void
    {
        $this->http->queueError($status, $type, $code, $param);

        try {
            $this->links->create(['amount' => 4999, 'currency' => 'EUR', 'expires_in' => 60]);
            self::fail('Expected a ' . $exception . '.');
        } catch (ApiException $e) {
            self::assertInstanceOf($exception, $e);
            self::assertSame($code, $e->errorCode);
            self::assertSame($param, $e->param);
        }
        self::assertCount(1, $this->http->requests, 'a 4xx is not retried');
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_link'));

        $link = $this->links->retrieve('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/payment-links/plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
        self::assertSame('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', $link->id);
    }

    public function testRetrieveAnUnknownLink(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->links->retrieve('plink_nope000000000000000000000');
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('payment_link'), Fixture::json('payment_link_deactivated')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->links->list(['limit' => 2, 'q' => 'INV-1001']);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/payment-links?limit=2&q=INV-1001', self::pathOf($request->url));
        self::assertCount(2, $page);
        self::assertTrue($page->hasMore);
        $expected = ['plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', 'plink_Min1mal0000000000000000'];
        self::assertSame($expected, array_map(static fn(PaymentLink $l) => $l->id, $page->data));

        self::assertSame($expected, array_map(static fn(PaymentLink $l) => $l->id, iterator_to_array($page->autoPaging(), false)));
        self::assertSame(
            '/payment-links?starting_after=plink_Min1mal0000000000000000&limit=2&q=INV-1001',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function statusFilters(): iterable
    {
        yield 'one enum' => [PaymentLinkStatus::Active, '/payment-links?status=active'];
        yield 'one string' => ['paid', '/payment-links?status=paid'];
        yield 'a comma-separated string' => ['active,paid', '/payment-links?status=active%2Cpaid'];
        yield 'a list of enums' => [[PaymentLinkStatus::Active, PaymentLinkStatus::Paid], '/payment-links?status=active%2Cpaid'];
        yield 'a mixed list' => [[PaymentLinkStatus::Expired, 'deactivated'], '/payment-links?status=expired%2Cdeactivated'];
        yield 'null is left out' => [null, '/payment-links'];
    }

    #[DataProvider('statusFilters')]
    public function testListByStatus(mixed $status, string $expectedPath): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $this->links->list(['status' => $status]);

        self::assertSame($expectedPath, self::pathOf($this->http->lastRequest()->url));
    }

    public function testListStatusIsKeptWhenPaging(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('payment_link')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        iterator_to_array($this->links->list(['status' => [PaymentLinkStatus::Active, PaymentLinkStatus::Paid]])->autoPaging(), false);

        self::assertSame(
            '/payment-links?starting_after=plink_5Rt8mN2pQ7rS1tUv3wY6zB8c&status=active%2Cpaid',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->links->list();

        self::assertSame('/payment-links', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->isEmpty());
    }

    public function testListPayments(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('payment_link_payment'), Fixture::json('payment_link_payment_unpaid')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->links->listPayments('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', ['limit' => 2]);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/payment-links/plink_5Rt8mN2pQ7rS1tUv3wY6zB8c/payments?limit=2', self::pathOf($request->url));
        self::assertCount(2, $page);
        $expected = ['pay_9xK2mN4pQ7rS1tUv', 'pay_Min1mal000000000'];
        self::assertSame($expected, array_map(static fn(PaymentLinkPayment $p) => $p->id, $page->data));

        self::assertSame($expected, array_map(static fn(PaymentLinkPayment $p) => $p->id, iterator_to_array($page->autoPaging(), false)));
        self::assertSame(
            '/payment-links/plink_5Rt8mN2pQ7rS1tUv3wY6zB8c/payments?starting_after=pay_Min1mal000000000&limit=2',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testListPaymentsWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $this->links->listPayments('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c');

        self::assertSame('/payment-links/plink_5Rt8mN2pQ7rS1tUv3wY6zB8c/payments', self::pathOf($this->http->lastRequest()->url));
    }

    public function testDeactivate(): void
    {
        $this->http->queueJson(200, Fixture::with('payment_link', ['status' => 'deactivated', 'deactivated_at' => '2026-11-06T14:00:00Z']));

        $link = $this->links->deactivate('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', 'deactivate-inv-1001');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/payment-links/plink_5Rt8mN2pQ7rS1tUv3wY6zB8c/deactivate', self::pathOf($request->url));
        self::assertSame('deactivate-inv-1001', $request->header('Idempotency-Key'));
        self::assertNull($request->body);
        self::assertSame(PaymentLinkStatus::Deactivated, $link->status);
        self::assertNotNull($link->deactivatedAt);
    }

    public function testDeactivateWithoutAKeyMakesOne(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_link_deactivated'));

        $this->links->deactivate('plink_Min1mal0000000000000000');

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    public function testDeactivateALinkThatIsNotActive(): void
    {
        $this->http->queueError(409, 'invalid_request_error', 'payment_link_not_active');

        try {
            $this->links->deactivate('plink_Min1mal0000000000000000');
            self::fail('Expected a ConflictException.');
        } catch (ConflictException $e) {
            self::assertSame('payment_link_not_active', $e->errorCode);
        }
        self::assertCount(1, $this->http->requests, 'not a busy 409: not retried');
    }

    /**
     * @return iterable<string, array{\Closure(PaymentLinkService): mixed, string, array<string, mixed>}>
     */
    public static function idCalls(): iterable
    {
        $link = Fixture::json('payment_link');
        yield 'retrieve' => [static fn(PaymentLinkService $s) => $s->retrieve('plink_1/../payments?x=1#y'), '/payment-links/plink_1%2F..%2Fpayments%3Fx%3D1%23y', $link];
        yield 'listPayments' => [static fn(PaymentLinkService $s) => $s->listPayments('plink_1/../x'), '/payment-links/plink_1%2F..%2Fx/payments', Fixture::page([], false)];
        yield 'deactivate' => [static fn(PaymentLinkService $s) => $s->deactivate('plink_1?x'), '/payment-links/plink_1%3Fx/deactivate', $link];
    }

    /**
     * @param \Closure(PaymentLinkService): mixed $call
     * @param array<string, mixed>                $response
     */
    #[DataProvider('idCalls')]
    public function testIdsAreEscapedInPaths(\Closure $call, string $expectedPath, array $response): void
    {
        $this->http->queueJson(200, $response);

        $call($this->links);

        self::assertSame($expectedPath, self::pathOf($this->http->lastRequest()->url));
    }

    /**
     * @return iterable<string, array{\Closure(PaymentLinkService): mixed}>
     */
    public static function emptyIdCalls(): iterable
    {
        yield 'retrieve' => [static fn(PaymentLinkService $s) => $s->retrieve(' ')];
        yield 'listPayments' => [static fn(PaymentLinkService $s) => $s->listPayments('')];
        yield 'deactivate' => [static fn(PaymentLinkService $s) => $s->deactivate(' ')];
    }

    /**
     * @param \Closure(PaymentLinkService): mixed $call
     */
    #[DataProvider('emptyIdCalls')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->links);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`paymentLinkId` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }

    public function testMalformedIdempotencyKeyIsRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            $this->links->create(['amount' => 4999, 'currency' => 'EUR'], 'short');
        } finally {
            self::assertSame([], $this->http->requests);
        }
    }

    public function testBadStatusInTheListIsRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            /** @phpstan-ignore argument.type (a wrong type on purpose) */
            $this->links->list(['status' => [new \stdClass()]]);
        } finally {
            self::assertSame([], $this->http->requests);
        }
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\CaptureMode;
use Routable\Enum\CardUsage;
use Routable\Enum\MitReason;
use Routable\Enum\OperationType;
use Routable\Enum\PaymentStatus;
use Routable\Enum\PaymentType;
use Routable\Enum\PayMethod;
use Routable\Exception\ApiException;
use Routable\Exception\ConflictException;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Resource\Payment;
use Routable\RoutableClient;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class PaymentServiceTest extends ApiTestCase
{
    public function testCreateHostedPayment(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $payment = $this->routable->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'customer' => ['email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'metadata' => ['user_id' => 'user-42', 'tier' => 'gold']],
            'return_url' => 'https://shop.example.com/return?order=1001',
            'cancel_url' => 'https://shop.example.com/cart',
            'expires_in' => 3600,
            'locale' => 'en',
            'save_card' => true,
            'card_usage' => CardUsage::Recurring,
            'capture_mode' => CaptureMode::Manual,
            'routing_profile' => 'rp_default',
            'checkout_brand' => 'cb_4Hq8mN2pQ7rS1tUv3wY6zB8c',
            'description' => 'Order #1001',
            'metadata' => ['order_id' => '1001'],
        ], 'order-1001');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/payments', self::pathOf($request->url));
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('order-1001', $request->header('Idempotency-Key'));
        self::assertSame([
            'amount' => 4999,
            'currency' => 'EUR',
            'customer' => ['email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'metadata' => ['user_id' => 'user-42', 'tier' => 'gold']],
            'return_url' => 'https://shop.example.com/return?order=1001',
            'cancel_url' => 'https://shop.example.com/cart',
            'expires_in' => 3600,
            'locale' => 'en',
            'save_card' => true,
            'card_usage' => 'recurring',
            'capture_mode' => 'manual',
            'routing_profile' => 'rp_default',
            'checkout_brand' => 'cb_4Hq8mN2pQ7rS1tUv3wY6zB8c',
            'description' => 'Order #1001',
            'metadata' => ['order_id' => '1001'],
        ], $this->http->lastJsonBody());
        self::assertStringContainsString('"return_url":"https://shop.example.com/return?order=1001"', (string) $request->body, 'slashes unescaped');

        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame('pay_Cr3atedHosted0001', $payment->id);
        self::assertSame('https://pay.example.com/p/pay_Cr3atedHosted0001#pcs_SuperSecretClientSecret123', $payment->checkout?->url);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function cardTokenPayments(): iterable
    {
        yield 'mit with enums' => [
            ['amount' => 999, 'currency' => 'GBP', 'card_token' => 'tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'type' => PaymentType::Mit, 'mit_reason' => MitReason::Recurring, 'sync' => true],
            ['amount' => 999, 'currency' => 'GBP', 'card_token' => 'tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'type' => 'mit', 'mit_reason' => 'recurring', 'sync' => true],
        ];
        yield 'cit with strings' => [
            ['amount' => 999, 'currency' => 'GBP', 'card_token' => 'tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'type' => 'cit', 'customer' => ['id' => 'cus_7Lp3xR8kN2vQ5wTy']],
            ['amount' => 999, 'currency' => 'GBP', 'card_token' => 'tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'type' => 'cit', 'customer' => ['id' => 'cus_7Lp3xR8kN2vQ5wTy']],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $expectedBody
     */
    #[DataProvider('cardTokenPayments')]
    public function testCreateCardTokenPayment(array $params, array $expectedBody): void
    {
        $this->http->queueJson(200, Fixture::json('payment_failed_mit'));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $payment = $this->routable->payments->create($params);

        self::assertSame($expectedBody, $this->http->lastJsonBody());
        self::assertSame(PaymentStatus::Failed, $payment->status);
    }

    public function testCreateCardFieldsPayment(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_card_fields'));

        $payment = $this->routable->payments->create([
            'amount' => 4250,
            'currency' => 'GBP',
            'card_token' => 'otok_4fQ9xT2mN7pR1sV8wY3zB6cD',
            'return_url' => 'https://shop.example.com/checkout/return',
            'customer' => ['id' => 'cus_7Lp3xR8kN2vQ5wTy'],
            'save_card' => true,
            'card_usage' => CardUsage::Recurring,
            'sync' => true,
            'metadata' => ['order_id' => '1001'],
        ], 'order-1001');

        self::assertSame([
            'amount' => 4250,
            'currency' => 'GBP',
            'card_token' => 'otok_4fQ9xT2mN7pR1sV8wY3zB6cD',
            'return_url' => 'https://shop.example.com/checkout/return',
            'customer' => ['id' => 'cus_7Lp3xR8kN2vQ5wTy'],
            'save_card' => true,
            'card_usage' => 'recurring',
            'sync' => true,
            'metadata' => ['order_id' => '1001'],
        ], $this->http->lastJsonBody());
        self::assertArrayNotHasKey('type', $this->http->lastJsonBody(), 'type is left out with an otok_');
        self::assertSame(PaymentStatus::RequiresAction, $payment->status);
        self::assertSame('https://acs.example-bank.test/challenge?session=Acs0Session0Mock', $payment->nextAction?->url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oneTimeTokenErrors(): iterable
    {
        yield 'used' => ['card_token_used'];
        yield 'expired' => ['card_token_expired'];
        yield 'not found' => ['card_not_found'];
    }

    #[DataProvider('oneTimeTokenErrors')]
    public function testCardFieldsTokenErrorsNameTheToken(string $code): void
    {
        $this->http->queueError(400, 'invalid_request_error', $code, 'card_token');

        try {
            $this->routable->payments->create(['amount' => 4250, 'currency' => 'GBP', 'card_token' => 'otok_4fQ9xT2mN7pR1sV8wY3zB6cD', 'return_url' => 'https://shop.example.com/r']);
            self::fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame('card_token', $e->param);
        }
        self::assertCount(1, $this->http->requests, 'not retried');
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_full'));

        $payment = $this->routable->payments->retrieve('pay_9xK2mN4pQ7rS1tUv');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/payments/pay_9xK2mN4pQ7rS1tUv', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $payment->id);
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('payment_full'), Fixture::json('payment_minimal')], false));

        $page = $this->routable->payments->list([
            'limit' => 2,
            'status' => PaymentStatus::Succeeded,
            'customer' => 'cus_7Lp3xR8kN2vQ5wTy',
            'checkout_brand' => 'cb_4Hq8mN2pQ7rS1tUv3wY6zB8c',
            'created_gte' => new \DateTimeImmutable('2026-10-01T00:00:00+02:00'),
            'created_lt' => '2026-10-11T00:00:00Z',
        ]);

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame(
            '/payments?limit=2&status=succeeded&customer=cus_7Lp3xR8kN2vQ5wTy&checkout_brand=cb_4Hq8mN2pQ7rS1tUv3wY6zB8c'
            . '&created_gte=2026-09-30T22%3A00%3A00Z&created_lt=2026-10-11T00%3A00%3A00Z',
            self::pathOf($request->url),
        );
        self::assertCount(2, $page);
        self::assertFalse($page->hasMore);
        self::assertSame(['pay_9xK2mN4pQ7rS1tUv', 'pay_Min1mal000000000'], array_map(static fn(Payment $p) => $p->id, $page->data));
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->routable->payments->list();

        self::assertSame('/payments', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->isEmpty());
    }

    public function testListAPaymentLinksPayments(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::with('payment_created', ['payment_link' => 'plink_5Rt8mN2pQ7rS1tUv3wY6zB8c'])], false));

        $page = $this->routable->payments->list(['payment_link' => 'plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', 'limit' => 10]);

        self::assertSame('/payments?payment_link=plink_5Rt8mN2pQ7rS1tUv3wY6zB8c&limit=10', self::pathOf($this->http->lastRequest()->url));
        self::assertSame('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', $page->data[0]->paymentLink);
    }

    /**
     * @return iterable<string, array{PayMethod|'paypal'}>
     */
    public static function paymentMethodParams(): iterable
    {
        yield 'as the enum' => [PayMethod::PayPal];
        yield 'as its value' => ['paypal'];
    }

    /**
     * @param PayMethod|'paypal' $method
     */
    #[DataProvider('paymentMethodParams')]
    public function testCreateWithAPaymentMethod(PayMethod|string $method): void
    {
        $this->http->queueJson(201, Fixture::with('payment_created', ['payment_method' => 'paypal']));

        $payment = $this->routable->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => $method,
        ]);

        self::assertSame([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => 'paypal',
        ], $this->http->lastJsonBody());
        self::assertSame(PayMethod::PayPal, $payment->paymentMethod);
    }

    public function testCreateLockedToItsPaymentMethod(): void
    {
        $this->http->queueJson(201, Fixture::with('payment_created', ['payment_method' => 'klarna', 'lock_payment_method' => true]));

        $payment = $this->routable->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => PayMethod::Klarna,
            'lock_payment_method' => true,
        ]);

        self::assertSame([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => 'klarna',
            'lock_payment_method' => true,
        ], $this->http->lastJsonBody());
        self::assertSame(PayMethod::Klarna, $payment->paymentMethod);
        self::assertTrue($payment->lockPaymentMethod);
    }

    public function testCreateCardOnlyWithABillingAddress(): void
    {
        $this->http->queueJson(201, Fixture::with('payment_created', [
            'payment_method' => 'card',
            'billing_address' => ['line1' => null, 'line2' => null, 'city' => 'Berlin', 'region' => null, 'postal_code' => '10115', 'country' => 'DE'],
        ]));

        $payment = $this->routable->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => PayMethod::Card,
            'billing_address' => ['city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'],
        ]);

        self::assertSame([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'payment_method' => 'card',
            'billing_address' => ['city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'],
        ], $this->http->lastJsonBody(), 'only the fields given');
        self::assertSame(PayMethod::Card, $payment->paymentMethod);
        self::assertNotNull($payment->billingAddress);
        self::assertSame('Berlin', $payment->billingAddress->city);
        self::assertSame('DE', $payment->billingAddress->country);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paymentMethodErrors(): iterable
    {
        yield 'no MID runs it' => ['payment_method_unavailable', 'payment_method'];
        yield 'takes the money at once' => ['payment_method_cant_hold', 'payment_method'];
        yield 'with save_card' => ['payment_method_not_allowed', 'payment_method'];
        yield 'currency not accepted' => ['currency_not_accepted', 'currency'];
        yield 'a billing address without a country' => ['invalid_billing_address', 'billing_address.country'];
        yield 'an empty billing city' => ['invalid_billing_address', 'billing_address.city'];
    }

    #[DataProvider('paymentMethodErrors')]
    public function testPaymentMethodErrorsAreInvalidRequests(string $code, string $param): void
    {
        $this->http->queueError(422, 'invalid_request_error', $code, $param);

        try {
            $this->routable->payments->create(['amount' => 4999, 'currency' => 'EUR', 'return_url' => 'https://shop.example.com/r', 'payment_method' => 'paypal']);
            self::fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame($param, $e->param);
        }
        self::assertCount(1, $this->http->requests, 'not retried');
    }

    public function testCreateWithItems(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $this->routable->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'items' => [
                ['name' => 'Blue T-shirt', 'sku' => 'TS-BLU-M', 'quantity' => 2, 'unit_amount' => 2000],
                ['name' => 'Shipping', 'sku' => null, 'quantity' => 1, 'unit_amount' => 1399],
                ['name' => 'Coupon SAVE10', 'quantity' => 1, 'unit_amount' => -400],
            ],
        ]);

        self::assertSame([
            'amount' => 4999,
            'currency' => 'EUR',
            'return_url' => 'https://shop.example.com/return',
            'items' => [
                ['name' => 'Blue T-shirt', 'sku' => 'TS-BLU-M', 'quantity' => 2, 'unit_amount' => 2000],
                ['name' => 'Shipping', 'sku' => null, 'quantity' => 1, 'unit_amount' => 1399],
                ['name' => 'Coupon SAVE10', 'quantity' => 1, 'unit_amount' => -400],
            ],
        ], $this->http->lastJsonBody(), 'a null sku is sent as null');
    }

    /**
     * @return iterable<string, array{int|null, string|null, array<string, int>|null}>
     */
    public static function captures(): iterable
    {
        yield 'full, with a key' => [null, 'capture-1001', null];
        yield 'partial, with a key' => [1000, 'capture-1001', ['amount' => 1000]];
        yield 'full, generated key' => [null, null, null];
        yield 'partial, generated key' => [1000, null, ['amount' => 1000]];
    }

    /**
     * @param array<string, int>|null $expectedBody
     */
    #[DataProvider('captures')]
    public function testCapture(?int $amount, ?string $idempotencyKey, ?array $expectedBody): void
    {
        $this->http->queueJson(202, Fixture::with('payment_minimal', [
            'status' => 'requires_capture',
            'capture_before' => '2026-10-18T08:00:00Z',
            'pending_operation' => ['type' => 'capture', 'amount' => $amount ?? 1500, 'requested_at' => '2026-10-11T08:05:00Z'],
        ]));

        $payment = $this->routable->payments->capture('pay_Min1mal000000000', $amount, $idempotencyKey);

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/payments/pay_Min1mal000000000/capture', self::pathOf($request->url));
        if ($idempotencyKey !== null) {
            self::assertSame($idempotencyKey, $request->header('Idempotency-Key'));
        } else {
            self::assertNotNull($request->header('Idempotency-Key'), 'the SDK makes a key');
        }
        self::assertSame($expectedBody, $this->http->lastJsonBody());
        self::assertSame($expectedBody === null ? null : 'application/json', $request->header('Content-Type'));
        self::assertSame(PaymentStatus::RequiresCapture, $payment->status, 'accepted, not yet captured');
        self::assertSame(OperationType::Capture, $payment->pendingOperation?->type);
        self::assertSame($amount ?? 1500, $payment->pendingOperation->amount);
    }

    /**
     * @return iterable<string, array{int, string, string, string|null, class-string<ApiException>}>
     */
    public static function captureErrors(): iterable
    {
        yield '409 payment_unexpected_state' => [409, 'conflict_error', 'payment_unexpected_state', null, ConflictException::class];
        yield '409 operation_in_progress' => [409, 'invalid_request_error', 'operation_in_progress', null, ConflictException::class];
        yield '422 invalid_amount' => [422, 'invalid_request_error', 'invalid_amount', 'amount', InvalidRequestException::class];
        yield '404 resource_missing' => [404, 'not_found_error', 'resource_missing', null, NotFoundException::class];
    }

    /**
     * @param class-string<ApiException> $class
     */
    #[DataProvider('captureErrors')]
    public function testCaptureErrorsAreThrownWithoutRetrying(int $status, string $type, string $code, ?string $param, string $class): void
    {
        $this->http->queueError($status, $type, $code, $param);
        $this->http->queueJson(202, Fixture::json('payment_minimal'));

        try {
            $this->routable->payments->capture('pay_Min1mal000000000', 99999);
            self::fail('Expected ' . $class);
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->httpStatus);
            self::assertSame($code, $e->errorCode);
            self::assertSame($param, $e->param);
        }
        self::assertCount(1, $this->http->requests, 'not retried');
        self::assertSame([], $this->sleeper->sleeps);
    }

    public function testCancelAnAuthorizationIsAccepted(): void
    {
        $this->http->queueJson(202, Fixture::with('payment_minimal', [
            'status' => 'requires_capture',
            'pending_operation' => ['type' => 'cancel', 'requested_at' => '2026-10-11T08:05:00Z'],
        ]));

        $payment = $this->routable->payments->cancel('pay_Min1mal000000000', 'cancel-1001');

        self::assertSame('cancel-1001', $this->http->lastRequest()->header('Idempotency-Key'));
        self::assertSame(PaymentStatus::RequiresCapture, $payment->status, 'accepted, not yet voided');
        self::assertSame(OperationType::Cancel, $payment->pendingOperation?->type);
        self::assertNull($payment->pendingOperation->amount);
    }

    public function testCancelOperationInProgressIsAConflict(): void
    {
        $this->http->queueError(409, 'invalid_request_error', 'operation_in_progress');

        $this->expectException(ConflictException::class);
        $this->routable->payments->cancel('pay_Min1mal000000000');
    }

    public function testCancel(): void
    {
        $this->http->queueJson(202, Fixture::with('payment_minimal', ['status' => 'canceled', 'cancellation_reason' => 'link_canceled']));

        $payment = $this->routable->payments->cancel('pay_Min1mal000000000');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/payments/pay_Min1mal000000000/cancel', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNotNull($request->header('Idempotency-Key'));
        self::assertSame(PaymentStatus::Canceled, $payment->status);
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_minimal'));
        $this->http->queueJson(202, Fixture::json('payment_minimal'));

        $this->routable->payments->retrieve('pay_1/../../customers?x=1#y');
        $this->routable->payments->cancel('pay 1');

        self::assertSame('/payments/pay_1%2F..%2F..%2Fcustomers%3Fx%3D1%23y', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/payments/pay%201/cancel', self::pathOf($this->http->requests[1]->url));
    }

    /**
     * @return iterable<string, array{\Closure(RoutableClient): mixed}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(RoutableClient $r) => $r->payments->retrieve('')];
        yield 'capture' => [static fn(RoutableClient $r) => $r->payments->capture(' ')];
        yield 'cancel' => [static fn(RoutableClient $r) => $r->payments->cancel('')];
    }

    /**
     * @param \Closure(RoutableClient): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->routable);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }

    public function testUnencodableBodyIsRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('can\'t be encoded as JSON');

        try {
            $this->routable->payments->create(['amount' => 1, 'currency' => 'EUR', 'description' => "\xB1\x31"]);
        } finally {
            self::assertSame([], $this->http->requests);
        }
    }

    /** create()'s payment_method type names every method the enum has, so static analysis accepts each one. */
    public function testCreatePaymentMethodTypeNamesEveryMethod(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Service/PaymentService.php');
        if (1 !== preg_match('/payment_method\?: PayMethod\|([^,\n]+),/', $source, $match)) {
            self::fail('create() has no payment_method type');
        }
        $named = array_map(static fn(string $v): string => trim($v, "'"), explode('|', $match[1]));

        $want = array_values(array_filter(
            array_map(static fn(PayMethod $m): string => $m->value, PayMethod::cases()),
            static fn(string $v): bool => $v !== PayMethod::Unknown->value,
        ));
        sort($named);
        sort($want);
        self::assertSame($want, $named);
    }
}

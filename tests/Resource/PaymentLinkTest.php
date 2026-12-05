<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\PaymentLinkStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\PaymentLink;
use Routable\Tests\Support\Fixture;

final class PaymentLinkTest extends TestCase
{
    public function testActiveReusableLink(): void
    {
        $data = Fixture::json('payment_link');
        $l = PaymentLink::fromArray($data);

        self::assertSame('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', $l->id);
        self::assertSame('https://pay.routable.sh/l/4fT9kP2mQ7rS1tUv3wY6zB', $l->url);
        self::assertSame(PaymentLinkStatus::Active, $l->status);
        self::assertSame(4999, $l->amount);
        self::assertSame('EUR', $l->currency);
        self::assertSame('Invoice INV-1001', $l->description);
        self::assertTrue($l->reusable);
        self::assertSame('rp_7Hj2kL9mN3pQ4rSt', $l->routingProfile);
        self::assertSame('cb_3Fg6hJ1kL8mN2pQr', $l->checkoutBrand);
        self::assertSame('2026-11-12T09:30:00+00:00', $l->expiresAt?->format(\DATE_ATOM));
        self::assertNull($l->deactivatedAt);
        self::assertSame(3, $l->paymentCount);
        self::assertSame(2, $l->paidCount);
        self::assertSame(9998, $l->amountPaid);
        self::assertSame('2026-11-05T09:30:00.123456+00:00', $l->createdAt->format('Y-m-d\TH:i:s.uP'));
        self::assertFalse($l->livemode);
        self::assertSame($data, $l->raw);
    }

    public function testDeactivatedSingleUseLinkWithNulls(): void
    {
        $l = PaymentLink::fromArray(Fixture::json('payment_link_deactivated'));

        self::assertSame(PaymentLinkStatus::Deactivated, $l->status);
        self::assertFalse($l->reusable);
        self::assertSame('2026-11-06T14:00:00+00:00', $l->deactivatedAt?->format(\DATE_ATOM));
        self::assertSame(0, $l->paymentCount);
        self::assertSame(0, $l->paidCount);
        self::assertSame(0, $l->amountPaid);
        self::assertTrue($l->livemode);
        foreach (['description', 'routingProfile', 'checkoutBrand'] as $property) {
            self::assertNull($l->{$property}, $property);
        }
    }

    /**
     * @return iterable<string, array{string, PaymentLinkStatus}>
     */
    public static function statuses(): iterable
    {
        yield 'active' => ['active', PaymentLinkStatus::Active];
        yield 'paid' => ['paid', PaymentLinkStatus::Paid];
        yield 'expired' => ['expired', PaymentLinkStatus::Expired];
        yield 'deactivated' => ['deactivated', PaymentLinkStatus::Deactivated];
        yield 'one this SDK does not know' => ['archived', PaymentLinkStatus::Unknown];
    }

    #[DataProvider('statuses')]
    public function testStatus(string $value, PaymentLinkStatus $expected): void
    {
        $data = Fixture::with('payment_link', ['status' => $value]);
        $l = PaymentLink::fromArray($data);

        self::assertSame($expected, $l->status);
        self::assertSame($value, $l->raw['status'], 'the value as sent stays on raw');
    }

    public function testLinkThatNeverExpires(): void
    {
        $l = PaymentLink::fromArray(Fixture::with('payment_link', ['expires_at' => null]));

        self::assertNull($l->expiresAt);
        self::assertSame(PaymentLinkStatus::Active, $l->status);
        self::assertArrayHasKey('expires_at', $l->raw);
    }

    public function testLeftOutNullableFieldsReadAsNull(): void
    {
        $l = PaymentLink::fromArray(Fixture::with('payment_link', [], ['description', 'routing_profile', 'checkout_brand', 'expires_at', 'deactivated_at']));

        foreach (['description', 'routingProfile', 'checkoutBrand', 'expiresAt', 'deactivatedAt'] as $property) {
            self::assertNull($l->{$property}, $property);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidLinks(): iterable
    {
        $required = ['id', 'url', 'status', 'amount', 'currency', 'reusable', 'payment_count', 'paid_count', 'amount_paid', 'created_at', 'livemode'];
        foreach ($required as $field) {
            yield 'missing ' . $field => [Fixture::with('payment_link', [], [$field]), $field, 'is missing'];
        }

        yield 'null url' => [Fixture::with('payment_link', ['url' => null]), 'url', 'is missing'];
        yield 'int id' => [Fixture::with('payment_link', ['id' => 42]), 'id', 'must be a string, got int'];
        yield 'string amount' => [Fixture::with('payment_link', ['amount' => '4999']), 'amount', 'must be an integer, got string'];
        yield 'string reusable' => [Fixture::with('payment_link', ['reusable' => 'true']), 'reusable', 'must be a boolean, got string'];
        yield 'status as int' => [Fixture::with('payment_link', ['status' => 1]), 'status', 'must be a string, got int'];
        yield 'description as int' => [Fixture::with('payment_link', ['description' => 7]), 'description', 'must be a string, got int'];
        yield 'routing_profile as int' => [Fixture::with('payment_link', ['routing_profile' => 7]), 'routing_profile', 'must be a string, got int'];
        yield 'checkout_brand as bool' => [Fixture::with('payment_link', ['checkout_brand' => true]), 'checkout_brand', 'must be a string, got bool'];
        yield 'float paid_count' => [Fixture::with('payment_link', ['paid_count' => 2.0]), 'paid_count', 'must be an integer, got float'];
        yield 'string amount_paid' => [Fixture::with('payment_link', ['amount_paid' => '9998']), 'amount_paid', 'must be an integer, got string'];
        yield 'bad expires_at' => [Fixture::with('payment_link', ['expires_at' => 'next week']), 'expires_at', 'must be an RFC 3339 date-time, got "next week"'];
        yield 'bad deactivated_at' => [Fixture::with('payment_link', ['deactivated_at' => 'today']), 'deactivated_at', 'must be an RFC 3339 date-time, got "today"'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidLinks')]
    public function testInvalidLinkNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            PaymentLink::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
            self::assertStringContainsString('`' . $field . '`', $e->getMessage());
        }
    }
}

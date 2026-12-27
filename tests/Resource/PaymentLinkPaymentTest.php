<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Enum\PaymentStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\PaymentLinkCard;
use Routable\Resource\PaymentLinkPayment;
use Routable\Tests\Support\Fixture;

final class PaymentLinkPaymentTest extends TestCase
{
    public function testPaidPayment(): void
    {
        $data = Fixture::json('payment_link_payment');
        $p = PaymentLinkPayment::fromArray($data);

        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $p->id);
        self::assertSame(PaymentStatus::Succeeded, $p->status);
        self::assertSame(4999, $p->amount);
        self::assertSame('EUR', $p->currency);
        self::assertSame(1000, $p->amountRefunded);
        self::assertSame('2026-11-05T10:15:00+00:00', $p->createdAt->format(\DATE_ATOM));
        self::assertSame($data, $p->raw);

        self::assertInstanceOf(PaymentLinkCard::class, $p->card);
        self::assertSame(CardBrand::Visa, $p->card->brand);
        self::assertSame('4242', $p->card->last4);
        self::assertSame(['brand' => 'visa', 'last4' => '4242', 'source' => 'entered'], $p->card->raw);
    }

    public function testPaymentWaitingForACardHasNoCard(): void
    {
        $p = PaymentLinkPayment::fromArray(Fixture::json('payment_link_payment_unpaid'));

        self::assertSame(PaymentStatus::RequiresPaymentMethod, $p->status);
        self::assertNull($p->card);
        self::assertSame(0, $p->amountRefunded);
    }

    public function testLeftOutCardReadsAsNull(): void
    {
        self::assertNull(PaymentLinkPayment::fromArray(Fixture::with('payment_link_payment', [], ['card']))->card);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(PaymentLinkPayment): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        yield 'status' => [['status' => 'disputed'], static fn(PaymentLinkPayment $p) => $p->status];
        yield 'card brand' => [['card' => ['brand' => 'rupay', 'last4' => '1234']], static fn(PaymentLinkPayment $p) => $p->card?->brand];
    }

    /**
     * @param array<string, mixed>                $override
     * @param \Closure(PaymentLinkPayment): mixed $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $override, \Closure $read): void
    {
        $data = Fixture::with('payment_link_payment', $override);
        $p = PaymentLinkPayment::fromArray($data);

        $value = $read($p);
        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
        self::assertSame($data, $p->raw, 'the value as sent stays on raw');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPayments(): iterable
    {
        foreach (['id', 'status', 'amount', 'currency', 'amount_refunded', 'created_at'] as $field) {
            yield 'missing ' . $field => [Fixture::with('payment_link_payment', [], [$field]), $field, 'is missing'];
        }

        yield 'string amount' => [Fixture::with('payment_link_payment', ['amount' => '4999']), 'amount', 'must be an integer, got string'];
        yield 'string amount_refunded' => [Fixture::with('payment_link_payment', ['amount_refunded' => '0']), 'amount_refunded', 'must be an integer, got string'];
        yield 'status as int' => [Fixture::with('payment_link_payment', ['status' => 1]), 'status', 'must be a string, got int'];
        yield 'bad created_at' => [Fixture::with('payment_link_payment', ['created_at' => 'today']), 'created_at', 'must be an RFC 3339 date-time, got "today"'];
        yield 'card a string' => [Fixture::with('payment_link_payment', ['card' => 'visa']), 'card', 'must be an object, got string'];
        yield 'card without last4' => [Fixture::set(Fixture::json('payment_link_payment'), 'card', ['brand' => 'visa']), 'card.last4', 'is missing'];
        yield 'card brand as int' => [Fixture::set(Fixture::json('payment_link_payment'), 'card.brand', 4), 'card.brand', 'must be a string, got int'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidPayments')]
    public function testInvalidPaymentNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            PaymentLinkPayment::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

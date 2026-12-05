<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Enum\CardFunding;
use Routable\Enum\CardRetention;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\Card;
use Routable\Tests\Support\Fixture;

final class CardTest extends TestCase
{
    public function testFullCard(): void
    {
        $data = Fixture::json('card_vaulted');
        $c = Card::fromArray($data);

        self::assertSame('tok_3hT8sK1mQ9wZ2xC4vB7nL0', $c->token);
        self::assertSame(CardBrand::Visa, $c->brand);
        self::assertSame('424242', $c->bin);
        self::assertSame('4242', $c->last4);
        self::assertSame(12, $c->expMonth);
        self::assertSame(2030, $c->expYear);
        self::assertSame('GB', $c->issuerCountry);
        self::assertSame(CardFunding::Credit, $c->funding);
        self::assertSame(CardRetention::Persistent, $c->retention);
        self::assertSame('fp_Xq8sL2mN4pR7tV9wY1zA3b', $c->fingerprint);
        self::assertSame('cus_7Lp3xR8kN2vQ5wTy', $c->customer);
        self::assertSame('2026-10-11T09:31:05+00:00', $c->createdAt->format(\DATE_ATOM));
        self::assertSame($data, $c->raw);
    }

    public function testMinimalCard(): void
    {
        $c = Card::fromArray(Fixture::json('card_vaulted_minimal'));

        self::assertSame('tok_Ephemera1Card0000000', $c->token);
        self::assertSame(CardBrand::Amex, $c->brand);
        self::assertSame(CardRetention::Ephemeral, $c->retention);
        self::assertNull($c->customer, 'a card not saved to a customer');
        self::assertNull($c->issuerCountry);
        self::assertNull($c->funding);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(Card): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        yield 'brand' => [Fixture::with('card_vaulted', ['brand' => 'rupay']), static fn(Card $c) => $c->brand];
        yield 'funding' => [Fixture::with('card_vaulted', ['funding' => 'charge']), static fn(Card $c) => $c->funding];
        yield 'retention' => [Fixture::with('card_vaulted', ['retention' => 'session']), static fn(Card $c) => $c->retention];
    }

    /**
     * @param array<string, mixed>    $data
     * @param \Closure(Card): mixed   $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $data, \Closure $read): void
    {
        $c = Card::fromArray($data);

        $value = $read($c);
        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
        self::assertSame($data, $c->raw, 'the value as sent stays on raw');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidCards(): iterable
    {
        foreach (['token', 'brand', 'bin', 'last4', 'exp_month', 'exp_year', 'retention', 'fingerprint', 'created_at'] as $required) {
            yield 'missing ' . $required => [Fixture::with('card_vaulted', [], [$required]), $required, 'is missing'];
        }

        yield 'int customer' => [Fixture::with('card_vaulted', ['customer' => 7]), 'customer', 'must be a string, got int'];
        yield 'float exp_year' => [Fixture::with('card_vaulted', ['exp_year' => 2030.0]), 'exp_year', 'must be an integer, got float'];
        yield 'bad created_at' => [Fixture::with('card_vaulted', ['created_at' => '2026-10-11']), 'created_at', 'must be an RFC 3339 date-time, got "2026-10-11"'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidCards')]
    public function testInvalidCardNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            Card::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

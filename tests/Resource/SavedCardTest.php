<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Enum\CardUsage;
use Routable\Enum\SavedCardStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\SavedCard;
use Routable\Tests\Support\Fixture;

final class SavedCardTest extends TestCase
{
    public function testFullSavedCard(): void
    {
        $data = Fixture::json('card_saved');
        $c = SavedCard::fromArray($data);

        self::assertSame('tok_3hT8sK1mQ9wZ2xC4vB7nL0', $c->cardToken);
        self::assertSame('cus_7Lp3xR8kN2vQ5wTy', $c->customer);
        self::assertSame('fp_Xq8sL2mN4pR7tV9wY1zA3b', $c->fingerprint);
        self::assertSame(CardBrand::Visa, $c->brand);
        self::assertSame('424242', $c->bin);
        self::assertSame('4242', $c->last4);
        self::assertSame(12, $c->expMonth);
        self::assertSame(2030, $c->expYear);
        self::assertSame('GB', $c->issuerCountry);
        self::assertSame(SavedCardStatus::Active, $c->status);
        self::assertSame(CardUsage::Recurring, $c->usage);
        self::assertSame('381234567890123', $c->storedCredential->networkTransactionId);
        self::assertSame(CardBrand::Visa, $c->storedCredential->scheme);
        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $c->storedCredential->initialPaymentId);
        self::assertSame('2026-10-11T09:31:05+00:00', $c->storedCredential->consentAt->format(\DATE_ATOM));
        self::assertSame($data['stored_credential'], $c->storedCredential->raw);
        self::assertSame('2026-10-11T11:00:00+00:00', $c->blockedAt?->format(\DATE_ATOM));
        self::assertTrue($c->isBlocked());
        self::assertSame('2026-10-11T09:31:05+00:00', $c->createdAt->format(\DATE_ATOM));
        self::assertSame('2026-10-11T10:00:00+00:00', $c->lastUsedAt?->format(\DATE_ATOM));
        self::assertSame($data, $c->raw);
    }

    public function testMinimalSavedCard(): void
    {
        $c = SavedCard::fromArray(Fixture::json('card_saved_minimal'));

        self::assertSame('tok_M1n1malSavedCard00000', $c->cardToken);
        self::assertSame(CardBrand::Mastercard, $c->brand);
        self::assertSame(SavedCardStatus::Expired, $c->status);
        self::assertSame(CardUsage::OnSession, $c->usage);
        self::assertSame('pay_Min1mal000000000', $c->storedCredential->initialPaymentId);
        self::assertSame('2026-01-15T10:00:00+01:00', $c->storedCredential->consentAt->format(\DATE_ATOM));
        self::assertNull($c->storedCredential->networkTransactionId);
        self::assertNull($c->storedCredential->scheme);
        self::assertNull($c->issuerCountry);
        self::assertNull($c->blockedAt);
        self::assertFalse($c->isBlocked());
        self::assertNull($c->lastUsedAt);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(SavedCard): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        $full = Fixture::json('card_saved');

        yield 'brand' => [Fixture::set($full, 'brand', 'rupay'), static fn(SavedCard $c) => $c->brand];
        yield 'status' => [Fixture::set($full, 'status', 'suspended'), static fn(SavedCard $c) => $c->status];
        yield 'usage' => [Fixture::set($full, 'usage', 'delayed_charge'), static fn(SavedCard $c) => $c->usage];
        yield 'stored_credential.scheme' => [Fixture::set($full, 'stored_credential.scheme', 'rupay'), static fn(SavedCard $c) => $c->storedCredential->scheme];
    }

    /**
     * @param array<string, mixed>        $data
     * @param \Closure(SavedCard): mixed  $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $data, \Closure $read): void
    {
        $c = SavedCard::fromArray($data);

        $value = $read($c);
        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
        self::assertSame($data, $c->raw, 'the value as sent stays on raw');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidSavedCards(): iterable
    {
        foreach (['card_token', 'customer', 'fingerprint', 'brand', 'bin', 'last4', 'exp_month', 'exp_year', 'status', 'usage', 'stored_credential', 'created_at'] as $required) {
            yield 'missing ' . $required => [Fixture::with('card_saved', [], [$required]), $required, 'is missing'];
        }
        $full = Fixture::json('card_saved');

        yield 'string exp_month' => [Fixture::set($full, 'exp_month', '12'), 'exp_month', 'must be an integer, got string'];
        yield 'bad blocked_at' => [Fixture::set($full, 'blocked_at', 'now'), 'blocked_at', 'must be an RFC 3339 date-time, got "now"'];
        yield 'stored_credential not an object' => [Fixture::set($full, 'stored_credential', 'x'), 'stored_credential', 'must be an object, got string'];
        yield 'stored_credential missing initial_payment_id' => [
            Fixture::set($full, 'stored_credential', ['consent_at' => '2026-10-11T09:31:05Z']),
            'stored_credential.initial_payment_id',
            'is missing',
        ];
        yield 'stored_credential bad consent_at' => [
            Fixture::set($full, 'stored_credential.consent_at', 5),
            'stored_credential.consent_at',
            'must be a string, got int',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidSavedCards')]
    public function testInvalidSavedCardNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            SavedCard::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

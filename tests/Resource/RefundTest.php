<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\RefundFailureCode;
use Routable\Enum\RefundReason;
use Routable\Enum\RefundSource;
use Routable\Enum\RefundStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\Refund;
use Routable\Tests\Support\Fixture;

final class RefundTest extends TestCase
{
    public function testFullRefund(): void
    {
        $data = Fixture::json('refund_full');
        $r = Refund::fromArray($data);

        self::assertSame('re_5Tg8hJ2kL9mN3pQr', $r->id);
        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $r->paymentId);
        self::assertSame(1000, $r->amount);
        self::assertSame('EUR', $r->currency);
        self::assertSame(RefundStatus::Failed, $r->status);
        self::assertSame('2026-10-11T10:15:00+00:00', $r->createdAt->format(\DATE_ATOM));
        self::assertFalse($r->livemode);
        self::assertSame(['ticket' => 'SUP-481'], $r->metadata);
        self::assertSame(RefundReason::RequestedByCustomer, $r->reason);
        self::assertSame('mid_backup01', $r->mid);
        self::assertSame(RefundFailureCode::Declined, $r->failureCode);
        self::assertNotNull($r->decline);
        self::assertSame('167', $r->decline->code);
        self::assertSame('Insufficient balance on merchant account', $r->decline->message);
        self::assertSame($data, $r->raw);
    }

    public function testDeclineWithWordsOnly(): void
    {
        $r = Refund::fromArray(Fixture::with('refund_full', ['decline' => ['message' => 'Refused']]));

        self::assertNotNull($r->decline);
        self::assertNull($r->decline->code);
        self::assertSame('Refused', $r->decline->message);
    }

    public function testMinimalRefund(): void
    {
        $r = Refund::fromArray(Fixture::json('refund_minimal'));

        self::assertSame('re_Min1mal000000000', $r->id);
        self::assertSame('pay_Min1mal000000000', $r->paymentId);
        self::assertSame(1500, $r->amount);
        self::assertSame('USD', $r->currency);
        self::assertSame(RefundStatus::Pending, $r->status);
        self::assertTrue($r->livemode);
        self::assertSame([], $r->metadata, 'metadata is optional and defaults to empty');
        foreach (['reason', 'mid', 'failureCode', 'decline'] as $property) {
            self::assertNull($r->{$property}, $property);
        }
    }

    public function testSucceededRefund(): void
    {
        $r = Refund::fromArray(Fixture::with('refund_minimal', ['status' => 'succeeded', 'reason' => 'duplicate', 'metadata' => []]));

        self::assertSame(RefundStatus::Succeeded, $r->status);
        self::assertSame(RefundReason::Duplicate, $r->reason);
        self::assertSame([], $r->metadata, 'an empty metadata object');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(Refund): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        yield 'status' => [['status' => 'reversed'], static fn(Refund $r) => $r->status];
        yield 'reason' => [['reason' => 'expired_uncaptured'], static fn(Refund $r) => $r->reason];
        yield 'failure_code' => [['failure_code' => 'insufficient_funds'], static fn(Refund $r) => $r->failureCode];
        yield 'source' => [['source' => 'terminal'], static fn(Refund $r) => $r->source];
    }

    public function testRefundMadeAtTheAcquirer(): void
    {
        $r = Refund::fromArray(Fixture::with('refund_minimal', ['status' => 'succeeded', 'source' => 'acquirer']));

        self::assertSame(RefundSource::Acquirer, $r->source);
        self::assertSame(RefundStatus::Succeeded, $r->status);
        self::assertNull($r->reason);
    }

    public function testRefundReversedByTheBank(): void
    {
        $r = Refund::fromArray(Fixture::with('refund_full', ['failure_code' => 'refund_reversed']));

        self::assertSame(RefundStatus::Failed, $r->status);
        self::assertSame(RefundFailureCode::RefundReversed, $r->failureCode);
    }

    public function testSourceIsTheApiWhenNotSent(): void
    {
        self::assertSame(RefundSource::Api, Refund::fromArray(Fixture::json('refund_minimal'))->source, 'an API from before sources');
        self::assertSame(RefundSource::Api, Refund::fromArray(Fixture::json('refund_full'))->source);
    }

    /**
     * @param array<string, mixed>    $override
     * @param \Closure(Refund): mixed $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $override, \Closure $read): void
    {
        $data = Fixture::with('refund_minimal', $override);
        $r = Refund::fromArray($data);

        $value = $read($r);
        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
        self::assertSame($data, $r->raw, 'the value as sent stays on raw');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidRefunds(): iterable
    {
        foreach (['id', 'payment_id', 'amount', 'currency', 'status', 'created_at', 'livemode'] as $required) {
            yield 'missing ' . $required => [Fixture::with('refund_minimal', [], [$required]), $required, 'is missing'];
        }

        yield 'null id' => [self::minimalWith(['id' => null]), 'id', 'is missing'];
        yield 'int payment_id' => [self::minimalWith(['payment_id' => 42]), 'payment_id', 'must be a string, got int'];
        yield 'string amount' => [self::minimalWith(['amount' => '1500']), 'amount', 'must be an integer, got string'];
        yield 'float amount' => [self::minimalWith(['amount' => 15.0]), 'amount', 'must be an integer, got float'];
        yield 'string livemode' => [self::minimalWith(['livemode' => 'true']), 'livemode', 'must be a boolean, got string'];
        yield 'status as int' => [self::minimalWith(['status' => 1]), 'status', 'must be a string, got int'];
        yield 'reason as bool' => [self::minimalWith(['reason' => true]), 'reason', 'must be a string, got bool'];
        yield 'failure_code as int' => [self::minimalWith(['failure_code' => 3]), 'failure_code', 'must be a string, got int'];
        yield 'mid as int' => [self::minimalWith(['mid' => 7]), 'mid', 'must be a string, got int'];
        yield 'decline a string' => [self::minimalWith(['decline' => 'no']), 'decline', 'must be an object, got string'];
        yield 'decline code as int' => [self::minimalWith(['decline' => ['code' => 5]]), 'decline.code', 'must be a string, got int'];
        yield 'source as int' => [self::minimalWith(['source' => 1]), 'source', 'must be a string, got int'];
        yield 'bad date' => [self::minimalWith(['created_at' => 'today']), 'created_at', 'must be an RFC 3339 date-time, got "today"'];
        yield 'metadata a list' => [self::minimalWith(['metadata' => ['a']]), 'metadata', 'must be an object, got list'];
        yield 'metadata value not a string' => [self::minimalWith(['metadata' => ['n' => 1]]), 'metadata.n', 'must be a string, got int'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidRefunds')]
    public function testInvalidRefundNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            Refund::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
            self::assertStringContainsString('`' . $field . '`', $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function minimalWith(array $overrides): array
    {
        return Fixture::with('refund_minimal', $overrides);
    }
}

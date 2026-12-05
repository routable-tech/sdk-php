<?php

declare(strict_types=1);

namespace Routable\Tests\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

final class DataTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dateTimes(): iterable
    {
        yield 'Z' => ['2026-10-11T09:30:00Z', '2026-10-11T09:30:00.000000+00:00'];
        yield 'lower-case z' => ['2026-10-11T09:30:00z', '2026-10-11T09:30:00.000000+00:00'];
        yield 'offset' => ['2026-10-11T11:30:00+02:00', '2026-10-11T11:30:00.000000+02:00'];
        yield 'milliseconds' => ['2026-10-11T09:30:00.123Z', '2026-10-11T09:30:00.123000+00:00'];
        yield 'nanoseconds (Go) truncated' => ['2026-10-11T09:30:00.123456789Z', '2026-10-11T09:30:00.123456+00:00'];
    }

    #[DataProvider('dateTimes')]
    public function testDateTime(string $value, string $expected): void
    {
        self::assertSame($expected, Data::dateTime(['at' => $value], 'at')->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDateTimes(): iterable
    {
        yield 'relative' => ['now'];
        yield 'date only' => ['2026-10-11'];
        yield 'space separator' => ['2026-10-11 09:30:00Z'];
        yield 'invalid month' => ['2026-13-11T09:30:00Z'];
    }

    #[DataProvider('invalidDateTimes')]
    public function testInvalidDateTime(string $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('`at` must be an RFC 3339 date-time');

        Data::dateTime(['at' => $value], 'at');
    }

    public function testNullableReadersTakeMissingAndNull(): void
    {
        foreach ([[], ['k' => null]] as $data) {
            self::assertNull(Data::nullableString($data, 'k'));
            self::assertNull(Data::nullableInt($data, 'k'));
            self::assertNull(Data::nullableFloat($data, 'k'));
            self::assertNull(Data::nullableBool($data, 'k'));
            self::assertNull(Data::nullableDateTime($data, 'k'));
            self::assertNull(Data::nullableEnum($data, 'k', CardBrand::class));
            self::assertNull(Data::nullableObject($data, 'k', static fn(array $o): array => $o));
            self::assertSame([], Data::list($data, 'k', static fn(array $o): array => $o, optional: true));
            self::assertSame([], Data::stringList($data, 'k', optional: true));
            self::assertSame([], Data::enumList($data, 'k', CardBrand::class, optional: true));
            self::assertSame([], Data::stringMap($data, 'k'));
        }
    }

    public function testRequiredListIsRequired(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('`items` is missing');

        Data::stringList([], 'items');
    }

    public function testEnumList(): void
    {
        self::assertSame([CardBrand::Visa, CardBrand::Unknown, CardBrand::Amex], Data::enumList(['b' => ['visa', 'elo', 'amex']], 'b', CardBrand::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidEnumLists(): iterable
    {
        yield 'missing' => [[], 'b', 'is missing'];
        yield 'not a list' => [['b' => 'visa'], 'b', 'must be a list, got string'];
        yield 'entry not a string' => [['b' => ['visa', 4]], 'b[1]', 'must be a string, got int'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidEnumLists')]
    public function testInvalidEnumList(array $data, string $field, string $problem): void
    {
        try {
            Data::enumList($data, 'b', CardBrand::class);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }

    public function testEmptyObjectIsAnObject(): void
    {
        self::assertSame([], Data::assertObject([]));
        self::assertSame(['a' => 1], Data::object(['o' => ['a' => 1]], 'o', static fn(array $o): array => $o));
    }

    public function testUnderBuildsPaths(): void
    {
        $e = (new UnexpectedValueException('is missing', 'category'))->under('decline')->under('[0]')->under('cards');
        self::assertSame('cards[0].decline.category', $e->field);
        self::assertSame('Unexpected response from the Routable API: `cards[0].decline.category` is missing', $e->getMessage());

        self::assertSame('data', (new UnexpectedValueException('must be an object'))->under('data')->field);
    }
}

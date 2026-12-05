<?php

declare(strict_types=1);

namespace Routable\Tests\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\PaymentStatus;
use Routable\Exception\InvalidArgumentException;
use Routable\Internal\Query;

final class QueryTest extends TestCase
{
    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function queries(): iterable
    {
        yield 'empty' => [[], ''];
        yield 'string and int' => [['customer' => 'cus_123', 'limit' => 50], 'customer=cus_123&limit=50'];
        yield 'booleans' => [['a' => true, 'b' => false], 'a=true&b=false'];
        yield 'nulls dropped' => [['status' => null, 'limit' => 10, 'customer' => null], 'limit=10'];
        yield 'only nulls' => [['status' => null], ''];
        yield 'enum' => [['status' => PaymentStatus::RequiresCapture], 'status=requires_capture'];
        yield 'UTC date' => [['created_gte' => new \DateTimeImmutable('2026-10-11T09:30:00Z')], 'created_gte=2026-10-11T09%3A30%3A00Z'];
        yield 'offset date is converted to UTC' => [['created_lt' => new \DateTime('2026-10-11T11:30:00+02:00')], 'created_lt=2026-10-11T09%3A30%3A00Z'];
        yield 'mutable date is not modified' => [['created_lt' => new \DateTime('2026-01-01T00:00:00-05:00')], 'created_lt=2026-01-01T05%3A00%3A00Z'];
        yield 'RFC 3986 encoding' => [['q' => 'a b&c=d/é'], 'q=a%20b%26c%3Dd%2F%C3%A9'];
        yield 'nested' => [['metadata' => ['order_id' => '1001', 'skip' => null]], 'metadata%5Border_id%5D=1001'];
        yield 'float' => [['rate' => 1.5], 'rate=1.5'];
        yield 'order kept' => [['z' => 1, 'a' => 2], 'z=1&a=2'];
    }

    /**
     * @param array<array-key, mixed> $params
     */
    #[DataProvider('queries')]
    public function testBuild(array $params, string $expected): void
    {
        self::assertSame($expected, Query::build($params));
    }

    public function testMutableDateIsLeftUntouched(): void
    {
        $date = new \DateTime('2026-10-11T11:30:00+02:00');
        Query::build(['created_lt' => $date]);

        self::assertSame('+02:00', $date->format('P'));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'object' => [new \stdClass(), '`bad` can\'t be stdClass'];
        yield 'closure' => [static fn() => 1, '`bad` can\'t be Closure'];
        yield 'nested object' => [['inner' => new \stdClass()], '`bad[inner]` can\'t be stdClass'];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesAreRefused(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Query::build(['bad' => $value]);
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Enum;

use PHPUnit\Framework\TestCase;
use Routable\Enum\EventType;

final class EventTypeTest extends TestCase
{
    /**
     * The cases are exactly the openapi's `EventType` values, so a new event type can't go unnoticed.
     */
    public function testCasesMatchTheOpenapi(): void
    {
        $path = __DIR__ . '/../../../../_backend/api/public/openapi.yaml';
        if (!is_file($path)) {
            self::markTestSkipped('The openapi is not next to the SDK (a standalone checkout).');
        }

        $values = [];
        $inEnum = false;
        foreach (file($path, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '    EventType:') {
                $inEnum = true;

                continue;
            }
            if ($inEnum && preg_match('/^ {8}- ([a-z_.]+)$/', $line, $m) === 1) {
                $values[] = $m[1];
            } elseif ($inEnum && preg_match('/^ {4}\S/', $line) === 1) {
                break;
            }
        }

        $cases = array_values(array_filter(
            array_map(static fn(EventType $t): string => $t->value, EventType::cases()),
            static fn(string $v): bool => $v !== 'unknown',
        ));
        self::assertNotSame([], $values);
        self::assertSame($values, $cases);
    }

    public function testUnknownTypeReadsAsUnknown(): void
    {
        self::assertSame(EventType::PaymentSucceeded, EventType::fromApi('payment.succeeded'));
        self::assertSame(EventType::Unknown, EventType::fromApi('dispute.created'));
    }
}

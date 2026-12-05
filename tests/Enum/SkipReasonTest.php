<?php

declare(strict_types=1);

namespace Routable\Tests\Enum;

use PHPUnit\Framework\TestCase;
use Routable\Enum\SkipReason;

final class SkipReasonTest extends TestCase
{
    /**
     * The cases are exactly the openapi's `SkippedMid.reason` values, so a new reason can't go unnoticed.
     */
    public function testCasesMatchTheOpenapi(): void
    {
        $path = __DIR__ . '/../../../../_backend/api/public/openapi.yaml';
        if (!is_file($path)) {
            self::markTestSkipped('The openapi is not next to the SDK (a standalone checkout).');
        }
        $spec = (string) file_get_contents($path);
        $found = preg_match('/^    SkippedMid:\n(?:.*\n)*?\s+enum: \[([^\]]+)\]/m', $spec, $m);
        self::assertSame(1, $found, 'SkippedMid.reason has no enum in the openapi');
        $values = array_map('trim', explode(',', str_replace("\n", ' ', $m[1])));
        sort($values);

        $cases = array_values(array_filter(
            array_map(static fn(SkipReason $r): string => $r->value, SkipReason::cases()),
            static fn(string $v): bool => $v !== 'unknown',
        ));
        sort($cases);

        self::assertSame($values, $cases);
    }

    public function testSameAcquirer(): void
    {
        self::assertSame(SkipReason::SameAcquirer, SkipReason::from('same_acquirer'));
    }
}

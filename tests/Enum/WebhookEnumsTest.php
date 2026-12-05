<?php

declare(strict_types=1);

namespace Routable\Tests\Enum;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\ApiEnum;
use Routable\Enum\WebhookDeliveryError;
use Routable\Enum\WebhookDeliveryStatus;
use Routable\Enum\WebhookEndpointStatus;

/**
 * The webhook enums' cases are exactly the openapi's values, in its order, so a new status or error can't go
 * unnoticed (as {@see EventTypeTest} does for event types).
 */
final class WebhookEnumsTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<ApiEnum>, string, string}>
     */
    public static function enums(): iterable
    {
        // The enum, the component schema it's in, and the start of the line (within that schema) holding it.
        yield 'endpoint status' => [WebhookEndpointStatus::class, 'WebhookEndpoint', '        status: '];
        yield 'delivery status' => [WebhookDeliveryStatus::class, 'WebhookDeliveryStatus', '      enum: '];
        yield 'delivery error' => [WebhookDeliveryError::class, 'WebhookDeliveryAttempt', '            - { type: string, enum: '];
    }

    /**
     * @param class-string<ApiEnum> $enum
     */
    #[DataProvider('enums')]
    public function testCasesMatchTheOpenapi(string $enum, string $schema, string $linePrefix): void
    {
        $values = self::openapiEnum($schema, $linePrefix);

        $cases = array_values(array_filter(
            array_map(static fn(\BackedEnum $case): string => (string) $case->value, $enum::cases()),
            static fn(string $v): bool => $v !== 'unknown',
        ));
        self::assertNotSame([], $values, "no enum found in {$schema}");
        self::assertSame($values, $cases);
    }

    /**
     * @param class-string<ApiEnum> $enum
     */
    #[DataProvider('enums')]
    public function testUnknownValueReadsAsUnknown(string $enum): void
    {
        self::assertSame('unknown', $enum::fromApi('something_new')->value);
    }

    /**
     * The values of the first flow-style `enum: [a, b]` on a line starting with `$linePrefix` inside the
     * component schema `$schema`.
     *
     * @return list<string>
     */
    private static function openapiEnum(string $schema, string $linePrefix): array
    {
        $path = __DIR__ . '/../../../../_backend/api/public/openapi.yaml';
        if (!is_file($path)) {
            self::markTestSkipped('The openapi is not next to the SDK (a standalone checkout).');
        }

        $inSchema = false;
        foreach (file($path, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === "    {$schema}:") {
                $inSchema = true;

                continue;
            }
            if (!$inSchema) {
                continue;
            }
            if (preg_match('/^ {4}\S/', $line) === 1) {
                break;
            }
            if (str_starts_with($line, $linePrefix) && preg_match('/enum: \[([^\]]*)\]/', $line, $m) === 1) {
                return array_map('trim', explode(',', $m[1]));
            }
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Enum;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\ApiEnum;
use Routable\Enum\AttemptStatus;
use Routable\Enum\AuthenticationFlow;
use Routable\Enum\AuthenticationResult;
use Routable\Enum\CancellationReason;
use Routable\Enum\CaptureMode;
use Routable\Enum\CardBrand;
use Routable\Enum\CardFunding;
use Routable\Enum\CardOutcome;
use Routable\Enum\CardRetention;
use Routable\Enum\CardSource;
use Routable\Enum\CardUsage;
use Routable\Enum\Connector;
use Routable\Enum\DeclineAdvice;
use Routable\Enum\DeclineCategory;
use Routable\Enum\DisputeState;
use Routable\Enum\FailureCode;
use Routable\Enum\MitReason;
use Routable\Enum\Mode;
use Routable\Enum\OperationType;
use Routable\Enum\PaymentLinkStatus;
use Routable\Enum\PaymentStatus;
use Routable\Enum\PaymentType;
use Routable\Enum\PayMethod;
use Routable\Enum\RefundFailureCode;
use Routable\Enum\RefundReason;
use Routable\Enum\RefundSource;
use Routable\Enum\RefundStatus;
use Routable\Enum\RoutingStrategy;
use Routable\Enum\SavedCardStatus;
use Routable\Enum\SkipReason;
use Routable\Tests\Openapi;

/**
 * Every payment, refund, customer and card enum has exactly the openapi's values (plus `unknown`), so a value the
 * API adds can't go unnoticed.
 */
final class OpenapiEnumsTest extends TestCase
{
    /**
     * @return iterable<string, array{0: class-string<ApiEnum>, 1: string, 2: string|null, 3?: list<string>}>
     */
    public static function enums(): iterable
    {
        // [enum, openapi schema, property within it (null: the schema is the enum), values it has besides]
        yield 'AttemptStatus' => [AttemptStatus::class, 'AttemptStatus', null];
        yield 'AuthenticationFlow' => [AuthenticationFlow::class, 'Authentication', 'flow'];
        yield 'AuthenticationResult' => [AuthenticationResult::class, 'Authentication', 'result'];
        yield 'CancellationReason' => [CancellationReason::class, 'Payment', 'cancellation_reason'];
        yield 'CaptureMode' => [CaptureMode::class, 'Payment', 'capture_mode'];
        yield 'CardBrand' => [CardBrand::class, 'CardBrand', null, ['link']]; // a payment's card only: testLinkIsAPaymentCardsBrand
        yield 'CardFunding' => [CardFunding::class, 'CardSummary', 'funding'];
        yield 'CardOutcome' => [CardOutcome::class, 'PaymentCard', 'outcome'];
        yield 'CardRetention' => [CardRetention::class, 'Card', 'retention'];
        yield 'CardSource' => [CardSource::class, 'CardSource', null];
        yield 'CardUsage' => [CardUsage::class, 'CardUsage', null];
        yield 'Connector' => [Connector::class, 'Connector', null];
        yield 'DeclineAdvice' => [DeclineAdvice::class, 'Decline', 'advice'];
        yield 'DeclineCategory' => [DeclineCategory::class, 'DeclineCategory', null];
        yield 'FailureCode' => [FailureCode::class, 'Payment', 'failure_code'];
        yield 'MitReason' => [MitReason::class, 'Payment', 'mit_reason'];
        yield 'Mode' => [Mode::class, 'Mode', null];
        yield 'OperationType' => [OperationType::class, 'Payment', 'pending_operation'];
        yield 'OperationType (last_operation_error)' => [OperationType::class, 'Payment', 'last_operation_error'];
        yield 'PaymentLinkStatus' => [PaymentLinkStatus::class, 'PaymentLinkStatus', null];
        yield 'PaymentStatus' => [PaymentStatus::class, 'PaymentStatus', null];
        yield 'PaymentType' => [PaymentType::class, 'Payment', 'type'];
        yield 'PayMethod' => [PayMethod::class, 'PaymentMethodChoice', null];
        yield 'PayMethod (payment)' => [PayMethod::class, 'Payment', 'payment_method'];
        yield 'PayMethod (create)' => [PayMethod::class, 'CreatePaymentRequest', 'payment_method'];
        yield 'DisputeState' => [DisputeState::class, 'DisputeState', null];
        yield 'RefundFailureCode' => [RefundFailureCode::class, 'Refund', 'failure_code'];
        yield 'RefundReason' => [RefundReason::class, 'Refund', 'reason'];
        yield 'RefundReason (create)' => [RefundReason::class, 'CreateRefundRequest', 'reason'];
        yield 'RefundSource' => [RefundSource::class, 'Refund', 'source'];
        yield 'RefundStatus' => [RefundStatus::class, 'Refund', 'status'];
        yield 'RoutingStrategy' => [RoutingStrategy::class, 'RoutingRule', 'candidates'];
        yield 'SavedCardStatus' => [SavedCardStatus::class, 'SavedCard', 'status'];
        yield 'SkipReason' => [SkipReason::class, 'SkippedMid', 'reason'];
    }

    /**
     * @param class-string<ApiEnum> $enum
     * @param list<string>          $besides
     */
    #[DataProvider('enums')]
    public function testCasesMatchTheOpenapi(string $enum, string $schema, ?string $property, array $besides = []): void
    {
        $values = [...self::openapiEnum($schema, $property), ...$besides];
        $values = array_values(array_filter($values, static fn(string $v): bool => $v !== 'null'));
        $values[] = 'unknown';
        $values = array_values(array_unique($values));
        sort($values);

        $cases = array_map(static fn(\BackedEnum $case): string => (string) $case->value, $enum::cases());
        sort($cases);

        self::assertSame($values, $cases, \sprintf('%s against %s%s', $enum, $schema, $property === null ? '' : '.' . $property));
    }

    /**
     * @param class-string<ApiEnum> $enum
     */
    #[DataProvider('enums')]
    public function testUnknownValuesReadAsUnknown(string $enum): void
    {
        self::assertSame('Unknown', $enum::fromApi('a_value_from_the_future')->name);
    }

    /**
     * The `link` brand is the openapi's for a payment's card, beside the brands every card can have.
     */
    public function testLinkIsAPaymentCardsBrand(): void
    {
        $spec = Openapi::spec();
        $brand = self::property($spec, self::schema($spec, 'CardSummary') ?? [], 'brand');
        self::assertIsArray($brand['oneOf'] ?? null);
        self::assertContains(['type' => 'string', 'enum' => ['link']], $brand['oneOf']);
        self::assertNotContains('link', self::openapiEnum('CardBrand', null));
    }

    /**
     * The values of a schema's enum, or of one of its properties' (its own, an `allOf` part's, or within it: an
     * array's items, a nullable `oneOf`, a `$ref`'d schema): the first enum found, depth first.
     *
     * @return list<string>
     */
    private static function openapiEnum(string $schema, ?string $property): array
    {
        $spec = Openapi::spec();
        $node = self::schema($spec, $schema);
        if ($node === null) {
            self::fail(\sprintf('No schema %s in the openapi', $schema));
        }
        if ($property !== null) {
            $node = self::property($spec, $node, $property);
            if ($node === null) {
                self::fail(\sprintf('No property %s.%s in the openapi', $schema, $property));
            }
        }
        $values = self::firstEnum($spec, $node, 0);
        if ($values === null) {
            self::fail(\sprintf('No enum for %s%s in the openapi', $schema, $property === null ? '' : '.' . $property));
        }

        return $values;
    }

    /**
     * @param array<mixed> $spec
     *
     * @return array<mixed>|null
     */
    private static function schema(array $spec, string $name): ?array
    {
        $schemas = \is_array($spec['components'] ?? null) && \is_array($spec['components']['schemas'] ?? null) ? $spec['components']['schemas'] : [];
        $schema = $schemas[$name] ?? null;

        return \is_array($schema) ? $schema : null;
    }

    /**
     * A `$ref` to a component schema read as that schema; anything else as it is.
     *
     * @param array<mixed> $spec
     * @param array<mixed> $node
     *
     * @return array<mixed>|null
     */
    private static function resolve(array $spec, array $node): ?array
    {
        $ref = $node['$ref'] ?? null;
        if (!\is_string($ref)) {
            return $node;
        }

        return str_starts_with($ref, '#/components/schemas/') ? self::schema($spec, substr($ref, \strlen('#/components/schemas/'))) : null;
    }

    /**
     * @param array<mixed> $spec
     * @param array<mixed> $schema
     *
     * @return array<mixed>|null
     */
    private static function property(array $spec, array $schema, string $property): ?array
    {
        $schema = self::resolve($spec, $schema) ?? [];
        $parts = [$schema, ...(\is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [])];
        foreach ($parts as $part) {
            $part = \is_array($part) ? self::resolve($spec, $part) : null;
            $found = \is_array($part['properties'] ?? null) ? ($part['properties'][$property] ?? null) : null;
            if (\is_array($found)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $spec
     * @param array<mixed> $node
     *
     * @return list<string>|null
     */
    private static function firstEnum(array $spec, array $node, int $depth): ?array
    {
        $node = self::resolve($spec, $node);
        if ($node === null || $depth > 8) {
            return null;
        }
        if (\is_array($node['enum'] ?? null)) {
            return array_values(array_map(static fn(mixed $v): string => \is_scalar($v) ? (string) $v : 'null', $node['enum']));
        }
        foreach (['items', 'oneOf', 'anyOf', 'allOf', 'properties'] as $key) {
            $child = $node[$key] ?? null;
            if (!\is_array($child)) {
                continue;
            }
            foreach ($key === 'items' ? [$child] : $child as $sub) {
                if (\is_array($sub) && ($found = self::firstEnum($spec, $sub, $depth + 1)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}

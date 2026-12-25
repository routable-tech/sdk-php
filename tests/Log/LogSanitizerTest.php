<?php

declare(strict_types=1);

namespace Routable\Tests\Log;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Log\LogSanitizer;

/**
 * The allowlist: named safe fields are kept, everything else becomes `[removed]`, at any depth.
 */
final class LogSanitizerTest extends TestCase
{
    /**
     * Field names that must never be logged, each with a value that would be recognised in a log line.
     */
    private const FORBIDDEN = [
        'number' => 'LEAK-number',
        'pan' => 'LEAK-pan',
        'card_number' => 'LEAK-card-number',
        'cvc' => 'LEAK-cvc',
        'cvv' => 'LEAK-cvv',
        'exp_month' => 'LEAK-exp-month',
        'exp_year' => 'LEAK-exp-year',
        'bin' => 'LEAK-bin',
        'last4' => 'LEAK-last4',
        'brand' => 'LEAK-brand',
        'fingerprint' => 'LEAK-fingerprint',
        'token' => 'LEAK-token',
        'card_token' => 'LEAK-card-token',
        'otok' => 'LEAK-otok',
        'tgtok' => 'LEAK-tgtok',
        'secret' => 'LEAK-secret',
        'client_secret' => 'LEAK-client-secret',
        'api_key' => 'LEAK-api-key',
        'key' => 'LEAK-key',
        'authorization' => 'LEAK-authorization',
        'Authorization' => 'LEAK-Authorization',
        'signature' => 'LEAK-signature',
        'webhook_signature' => 'LEAK-webhook-signature',
        'url' => 'LEAK-url',
        'return_url' => 'LEAK-return-url',
        'cancel_url' => 'LEAK-cancel-url',
        'checkout_url' => 'LEAK-checkout-url',
        'redirect_url' => 'LEAK-redirect-url',
        'acs_url' => 'LEAK-acs-url',
        'ticket' => 'LEAK-ticket',
        'checkout' => 'LEAK-checkout',
        'name' => 'LEAK-name',
        'first_name' => 'LEAK-first-name',
        'last_name' => 'LEAK-last-name',
        'email' => 'LEAK-email',
        'phone' => 'LEAK-phone',
        'address' => 'LEAK-address',
        'line1' => 'LEAK-line1',
        'line2' => 'LEAK-line2',
        'city' => 'LEAK-city',
        'street' => 'LEAK-street',
        'shipping_address' => 'LEAK-shipping-address',
        'customer_details' => 'LEAK-customer-details',
        'ip' => 'LEAK-ip',
        'ip_address' => 'LEAK-ip-address',
        'message' => 'LEAK-message',
        'failure_message' => 'LEAK-failure-message',
        'description' => 'LEAK-description',
        'metadata' => 'LEAK-metadata',
        'items' => 'LEAK-items',
        'auth_code' => 'LEAK-auth-code',
        'network_transaction_id' => 'LEAK-ntid',
        'unknown_future_field' => 'LEAK-future',
    ];

    /**
     * Wraps a field the ways it can arrive: at the top, inside each kind of nested object, and deep down.
     *
     * @return iterable<string, array{\Closure(array<array-key, mixed>): array<array-key, mixed>}>
     */
    public static function depths(): iterable
    {
        yield 'top level' => [static fn(array $f): array => $f];
        yield 'in error' => [static fn(array $f): array => ['error' => $f]];
        yield 'in a list page' => [static fn(array $f): array => ['data' => [$f]]];
        yield 'in an event' => [static fn(array $f): array => ['data' => ['object' => $f]]];
        yield 'in next_action' => [static fn(array $f): array => ['next_action' => $f]];
        yield 'in cards' => [static fn(array $f): array => ['cards' => [$f]]];
        yield 'in attempts' => [static fn(array $f): array => ['attempts' => [$f]]];
        yield 'in a card decline' => [static fn(array $f): array => ['cards' => [['decline' => $f]]]];
        yield 'in customer as an object' => [static fn(array $f): array => ['customer' => $f]];
        yield 'deep' => [static fn(array $f): array => ['data' => [['object' => ['cards' => [['decline' => ['error' => $f]]]]]]]];
    }

    /**
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $wrap
     */
    #[DataProvider('depths')]
    public function testForbiddenFieldsNeverSurvive(\Closure $wrap): void
    {
        foreach (self::FORBIDDEN as $field => $value) {
            foreach ([$value, [$value], ['nested' => $value], ['id' => $value]] as $shape) {
                $out = json_encode(LogSanitizer::body($wrap([$field => $shape])), \JSON_THROW_ON_ERROR);
                self::assertStringNotContainsString('LEAK', $out, $field);
                self::assertStringContainsString('[removed]', $out, $field);
            }
        }
    }

    public function testNoForbiddenFieldIsOnTheAllowlist(): void
    {
        self::assertSame([], array_values(array_intersect(LogSanitizer::ALLOWED_FIELDS, array_keys(self::FORBIDDEN))));
    }

    /**
     * A billing address keeps what places it (country, region, postal code, when each looks harmless), never its street
     * lines or city.
     */
    public function testBillingAddressKeepsOnlyWhereItIs(): void
    {
        self::assertSame(
            ['payment_method' => 'card', 'billing_address' => ['line1' => '[removed]', 'line2' => '[removed]', 'city' => '[removed]', 'region' => 'NH', 'postal_code' => '1015CJ', 'country' => 'NL']],
            LogSanitizer::body(['payment_method' => 'card', 'billing_address' => [
                'line1' => 'Keizersgracht 1', 'line2' => '2nd floor', 'city' => 'Amsterdam', 'region' => 'NH', 'postal_code' => '1015CJ', 'country' => 'NL',
            ]]),
        );
        self::assertSame(
            ['billing_address' => ['region' => '[removed]', 'postal_code' => '[removed]', 'country' => 'GB']],
            LogSanitizer::body(['billing_address' => ['region' => 'Greater London', 'postal_code' => 'SW1A 1AA', 'country' => 'GB']]),
            'values with spaces are free text',
        );
        self::assertSame(['billing_address' => null], LogSanitizer::body(['billing_address' => null]));
    }

    public function testTheLockOnAPaymentMethodIsKept(): void
    {
        self::assertSame(
            ['payment_method' => 'klarna', 'lock_payment_method' => true],
            LogSanitizer::body(['payment_method' => 'klarna', 'lock_payment_method' => true]),
        );
    }

    public function testASafeFieldInsideAnUnknownContainerIsRemovedWithIt(): void
    {
        self::assertSame(
            ['metadata' => '[removed]', 'checkout' => '[removed]'],
            LogSanitizer::body(['metadata' => ['status' => 'LEAK'], 'checkout' => ['id' => 'LEAK']]),
        );
    }

    public function testSafeFieldsAreKept(): void
    {
        $body = [
            'id' => 'pay_9xK2mN4pQ7rS1tUv',
            'object' => 'payment',
            'status' => 'requires_capture',
            'amount' => 4999,
            'currency' => 'EUR',
            'livemode' => false,
            'failure_code' => 'declined',
            'exchange_rate' => 0.8643728746,
            'created_at' => '2026-10-11T09:31:00.123456789Z',
            'capture_before' => '2026-10-18T09:32:32+00:00',
            'approved_mid' => null,
            'error' => ['type' => 'invalid_request_error', 'code' => 'invalid_amount', 'param' => 'customer_details.email', 'request_id' => 'req_abc'],
            'data' => [['id' => 're_1', 'payment_id' => 'pay_1', 'code' => '05']],
            'next_action' => ['type' => 'redirect'],
            'has_more' => true,
        ];

        self::assertSame($body, LogSanitizer::body($body));
    }

    /**
     * Every field on the allowlist is kept, whichever safe value it holds.
     *
     * @return iterable<string, array{string}>
     */
    public static function allowedFields(): iterable
    {
        foreach (LogSanitizer::ALLOWED_FIELDS as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('allowedFields')]
    public function testEachAllowedFieldIsKept(string $field): void
    {
        self::assertSame([$field => 'safe_value'], LogSanitizer::body([$field => 'safe_value']));
    }

    /**
     * Values that must go even under an allowed field name.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function dangerousValues(): iterable
    {
        yield 'one-time token' => ['otok_3hT8sK1mQ9wZ2xC4'];
        yield 'test gateway token' => ['tgtok_3hT8sK1mQ9wZ2xC4'];
        yield 'card token' => ['tok_3hT8sK1mQ9wZ2xC4'];
        yield 'card token, upper case' => ['TOK_3hT8sK1mQ9wZ2xC4'];
        yield 'card token after a prefix' => ['x:tok_3hT8sK1mQ9wZ2xC4'];
        yield 'secret test key' => ['sk_test_51FakeKey'];
        yield 'secret live key' => ['sk_live_51FakeKey'];
        yield 'public key' => ['pk_test_51FakeKey'];
        yield 'webhook secret' => ['whsec_abc123'];
        yield 'fingerprint' => ['fp_Xq8sL2mN4pR7tV9w'];
        yield 'url' => ['https://shop.example.com/return?x=1'];
        yield 'email' => ['jane@example.com'];
        yield 'free text' => ['Jane Doe'];
        yield 'bearer header' => ['Bearer abc'];
        yield 'card number' => ['4242424242424242'];
        yield 'card number with dashes' => ['4242-4242-4242-4242'];
        yield 'card number with spaces' => ['4242 4242 4242 4242'];
        yield 'card number as an int' => [4242424242424242];
        yield 'card number as a float' => [4242424242424242.0];
        yield 'card number inside a string' => ['x4242424242424242y'];
        yield 'IPv4' => ['203.0.113.7'];
        yield 'IPv6' => ['2001:db8::1'];
        yield 'log line injection' => ["ok\nlevel=error event=fake"];
        yield 'trailing newline' => ["ok\n"];
        yield 'invalid UTF-8' => ["ok\xC3\x28"];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'empty' => [''];
    }

    #[DataProvider('dangerousValues')]
    public function testDangerousValuesGoEvenUnderAnAllowedName(mixed $value): void
    {
        self::assertSame(['id' => '[removed]'], LogSanitizer::body(['id' => $value]));
        self::assertSame(['data' => [['code' => '[removed]']]], LogSanitizer::body(['data' => [['code' => $value]]]));
    }

    public function testTheLongestValueIsKept(): void
    {
        $value = str_repeat('a', 128);

        self::assertSame(['id' => $value], LogSanitizer::body(['id' => $value]));
    }

    public function testErrorCodesThatMentionTokensAreKept(): void
    {
        $body = ['code' => 'card_token_used', 'param' => 'card_token'];

        self::assertSame($body, LogSanitizer::body($body));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function unsafeKeys(): iterable
    {
        yield 'email as a key' => [['jane@example.com' => 1], ['[removed]' => '[removed]']];
        yield 'token as a key' => [['tok_abc' => 1], ['[removed]' => '[removed]']];
        yield 'card number as a key' => [[4242424242424242 => 1], ['[removed]' => '[removed]']];
        yield 'plain unknown key' => [['other' => 1], ['other' => '[removed]']];
        yield 'numeric key in an object' => [['id' => 'x', 7 => 'LEAK'], ['id' => 'x', 7 => '[removed]']];
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<array-key, mixed> $expected
     */
    #[DataProvider('unsafeKeys')]
    public function testUnsafeKeysGoToo(array $body, array $expected): void
    {
        self::assertSame($expected, LogSanitizer::body($body));
    }

    public function testScalarsInAListAreRemoved(): void
    {
        self::assertSame(['data' => ['[removed]', '[removed]', ['id' => 'x']]], LogSanitizer::body(['data' => ['LEAK', 7, ['id' => 'x']]]));
    }

    public function testATooDeepBodyIsCutOff(): void
    {
        $body = ['id' => 'LEAK'];
        for ($i = 0; $i < 40; ++$i) {
            $body = ['data' => $body];
        }

        $out = json_encode(LogSanitizer::body($body), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('LEAK', $out);
        self::assertStringContainsString('[removed]', $out);
    }

    /**
     * @return iterable<string, array{string|null, array<array-key, mixed>|null}>
     */
    public static function encodedBodies(): iterable
    {
        yield 'no body' => [null, null];
        yield 'empty string' => ['', null];
        yield 'blank' => ["  \n", null];
        yield 'an object' => ['{"id":"pay_1","email":"LEAK"}', ['id' => 'pay_1', 'email' => '[removed]']];
        yield 'the empty object' => ['{}', []];
        yield 'HTML from a proxy' => ['<html>LEAK</html>', ['body' => '[removed]']];
        yield 'truncated JSON' => ['{"id":"LEAK', ['body' => '[removed]']];
        yield 'a JSON string' => ['"LEAK"', ['body' => '[removed]']];
        yield 'a JSON number' => ['4242424242424242', ['body' => '[removed]']];
        yield 'a JSON list' => ['["LEAK"]', ['body' => '[removed]']];
        yield 'too deep for JSON' => [str_repeat('[', 200) . str_repeat(']', 200), ['body' => '[removed]']];
    }

    /**
     * @param array<array-key, mixed>|null $expected
     */
    #[DataProvider('encodedBodies')]
    public function testJson(?string $encoded, ?array $expected): void
    {
        self::assertSame($expected, LogSanitizer::json($encoded));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paths(): iterable
    {
        yield 'plain' => ['/v1/payments', '/v1/payments'];
        yield 'an ID' => ['/v1/payments/pay_9xK2mN4pQ7rS1tUv/capture', '/v1/payments/pay_9xK2mN4pQ7rS1tUv/capture'];
        yield 'a card token' => ['/v1/cards/tok_3hT8sK1mQ9wZ2xC4', '/v1/cards/[removed]'];
        yield 'a saved card' => ['/v1/customers/cus_7Lp3/cards/tok_3hT8/unblock', '/v1/customers/cus_7Lp3/cards/[removed]/unblock'];
        yield 'an escaped email' => ['/v1/customers/jane%40example.com', '/v1/customers/[removed]'];
        yield 'an escaped space' => ['/v1/customers/jane%20doe', '/v1/customers/[removed]'];
        yield 'a card number' => ['/v1/cards/4242424242424242', '/v1/cards/[removed]'];
        yield 'a secret key' => ['/v1/sk_live_abc/payments', '/v1/[removed]/payments'];
        yield 'the root' => ['/', '/'];
    }

    #[DataProvider('paths')]
    public function testPath(string $path, string $expected): void
    {
        self::assertSame($expected, LogSanitizer::path($path));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function texts(): iterable
    {
        yield 'null' => [null, null];
        yield 'a request ID' => ['req_abc123', 'req_abc123'];
        yield 'a code' => ['payment_busy', 'payment_busy'];
        yield 'a dangerous value' => ['tok_abc', '[removed]'];
        yield 'a header with a line break' => ["req_abc\r\nX: y", '[removed]'];
    }

    #[DataProvider('texts')]
    public function testText(?string $value, ?string $expected): void
    {
        self::assertSame($expected, LogSanitizer::text($value));
    }
}

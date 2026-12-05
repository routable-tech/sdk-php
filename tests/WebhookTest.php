<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Exception\RoutableException;
use Routable\Exception\SignatureVerificationException;
use Routable\Resource\Event;
use Routable\Webhook;

#[CoversClass(Webhook::class)]
#[CoversClass(Event::class)]
#[CoversClass(SignatureVerificationException::class)]
final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_current0123456789abcdefABCDEF';
    private const OLD_SECRET = 'whsec_previous0123456789abcdefABCD';
    private const WRONG_SECRET = 'whsec_wrong0123456789abcdefABCDEFG';
    private const NOW = 1759320000;

    // ── Signature computation ──

    public function testComputeSignatureMatchesTheServerVector(): void
    {
        // Same vector as the Go signer's test (internal/notification/domain/signature_test.go), cross-checked
        // with `openssl dgst -sha256 -hmac whsec_new`.
        self::assertSame(
            '97dcb1c32f2329f75787548e4c435c79d6d926f2fc115bdb9854809a36dfcc52',
            Webhook::computeSignature(1759320000, '{"id":"evt_1"}', 'whsec_new'),
        );
    }

    // ── Accepted signatures ──

    public function testValidSingleSignature(): void
    {
        $payload = self::payload();
        $event = Webhook::constructEvent($payload, self::header(self::NOW, $payload, self::SECRET), self::SECRET, now: self::NOW);

        self::assertSame('evt_0123456789abcdefABCD', $event->id);
        self::assertSame('payment.succeeded', $event->type);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rollSecretProvider(): iterable
    {
        yield 'merchant holds the new secret (first v1)' => [self::SECRET];
        yield 'merchant still holds the old secret (second v1)' => [self::OLD_SECRET];
    }

    #[DataProvider('rollSecretProvider')]
    public function testDuringASecretRollEitherSignatureMatches(string $held): void
    {
        $payload = self::payload();
        $header = self::header(self::NOW, $payload, self::SECRET, self::OLD_SECRET);

        Webhook::verifySignature($payload, $header, $held, now: self::NOW);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function secretListProvider(): iterable
    {
        yield 'matching secret first' => [[self::SECRET, self::WRONG_SECRET]];
        yield 'matching secret last' => [[self::WRONG_SECRET, self::SECRET]];
        yield 'only the matching secret' => [[self::SECRET]];
    }

    /**
     * @param list<string> $secrets
     */
    #[DataProvider('secretListProvider')]
    public function testAListOfSecretsAcceptsAnyMatch(array $secrets): void
    {
        $payload = self::payload();
        $event = Webhook::constructEvent($payload, self::header(self::NOW, $payload, self::SECRET), $secrets, now: self::NOW);

        self::assertSame('evt_0123456789abcdefABCD', $event->id);
    }

    public function testAListOfSecretsWithNoMatchIsRejected(): void
    {
        $payload = self::payload();
        $header = self::header(self::NOW, $payload, self::SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, $header, [self::WRONG_SECRET, self::OLD_SECRET], now: self::NOW));
        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tolerantHeaderProvider(): iterable
    {
        $sig = Webhook::computeSignature(self::NOW, self::payload(), self::SECRET);
        $t = (string) self::NOW;

        yield 'spaces around parts' => [" t={$t} , v1={$sig} "];
        yield 'spaces around keys and values' => ["t = {$t},v1 = {$sig}"];
        yield 'tabs and newlines' => ["\tt={$t},\n v1={$sig}\n"];
        yield 'v1 before t' => ["v1={$sig},t={$t}"];
        yield 'unknown v0 scheme ignored' => ["t={$t},v0=deadbeef,v1={$sig}"];
        yield 'unknown future scheme ignored' => ["t={$t},v1={$sig},v2=" . str_repeat('a', 64)];
        yield 'non-matching v1 next to a matching one' => ["t={$t},v1=" . str_repeat('0', 64) . ",v1={$sig}"];
        yield 'uppercase hex' => ["t={$t},v1=" . strtoupper($sig)];
    }

    #[DataProvider('tolerantHeaderProvider')]
    public function testTolerantHeaderFormsAreAccepted(string $header): void
    {
        Webhook::verifySignature(self::payload(), $header, self::SECRET, now: self::NOW);
        $this->addToAssertionCount(1);
    }

    // ── Rejected signatures ──

    public function testWrongSecretIsRejected(): void
    {
        $payload = self::payload();
        $header = self::header(self::NOW, $payload, self::SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, $header, self::WRONG_SECRET, now: self::NOW));
        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tamperedPayloadProvider(): iterable
    {
        $payload = self::payload();

        yield 'amount changed' => [str_replace('"amount":500', '"amount":5000', $payload)];
        yield 'trailing newline removed' => [rtrim($payload)];
        yield 're-encoded JSON' => [json_encode(json_decode($payload, true), JSON_THROW_ON_ERROR)];
        yield 'extra whitespace' => [$payload . ' '];
    }

    #[DataProvider('tamperedPayloadProvider')]
    public function testTamperedPayloadIsRejected(string $tampered): void
    {
        $header = self::header(self::NOW, self::payload(), self::SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature($tampered, $header, self::SECRET, now: self::NOW));
        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    public function testSignatureForAnotherTimestampIsRejected(): void
    {
        $payload = self::payload();
        $sig = Webhook::computeSignature(self::NOW - 10, $payload, self::SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, 't=' . self::NOW . ",v1={$sig}", self::SECRET, now: self::NOW));
        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    /**
     * @return iterable<string, array{int, int, ?string}>
     */
    public static function timestampProvider(): iterable
    {
        // [signed at relative to now, tolerance, expected reason or null when accepted]
        yield 'now' => [0, 300, null];
        yield 'exactly at the old edge' => [-300, 300, null];
        yield 'one second too old' => [-301, 300, SignatureVerificationException::TIMESTAMP_TOO_OLD];
        yield 'an hour old' => [-3600, 300, SignatureVerificationException::TIMESTAMP_TOO_OLD];
        yield 'exactly at the future edge' => [300, 300, null];
        yield 'one second too far ahead' => [301, 300, SignatureVerificationException::TIMESTAMP_IN_FUTURE];
        yield 'custom tolerance accepts' => [-50, 60, null];
        yield 'custom tolerance rejects' => [-61, 60, SignatureVerificationException::TIMESTAMP_TOO_OLD];
        yield 'tolerance 0 disables the check (old)' => [-86400 * 365, 0, null];
        yield 'tolerance 0 disables the check (future)' => [86400 * 365, 0, null];
        yield 'negative tolerance disables the check' => [-86400, -1, null];
    }

    #[DataProvider('timestampProvider')]
    public function testTimestampTolerance(int $offset, int $tolerance, ?string $reason): void
    {
        $payload = self::payload();
        $header = self::header(self::NOW + $offset, $payload, self::SECRET);
        $verify = fn() => Webhook::verifySignature($payload, $header, self::SECRET, $tolerance, self::NOW);

        if ($reason === null) {
            $verify();
            $this->addToAssertionCount(1);

            return;
        }
        self::assertSame($reason, self::expectFailure($verify)->reason);
    }

    public function testDefaultsToTheCurrentTime(): void
    {
        $payload = self::payload();

        Webhook::verifySignature($payload, self::header(time(), $payload, self::SECRET), self::SECRET);
        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, self::header(time() - 3600, $payload, self::SECRET), self::SECRET));
        self::assertSame(SignatureVerificationException::TIMESTAMP_TOO_OLD, $e->reason);
    }

    public function testAForgedSignatureWithAnOldTimestampReportsTheSignatureNotTheAge(): void
    {
        // The signature is checked first, so an "too old" error always means an authentic but stale request.
        $payload = self::payload();
        $header = self::header(self::NOW - 3600, $payload, self::WRONG_SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, $header, self::SECRET, now: self::NOW));
        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedHeaderProvider(): iterable
    {
        $sig = str_repeat('a', 64);
        $t = (string) self::NOW;

        yield 'empty' => ['', SignatureVerificationException::MISSING_HEADER];
        yield 'only spaces' => ['   ', SignatureVerificationException::MISSING_HEADER];
        yield 'no key-value pairs' => ['garbage', SignatureVerificationException::MALFORMED_HEADER];
        yield 'empty part' => ["t={$t},,v1={$sig}", SignatureVerificationException::MALFORMED_HEADER];
        yield 'trailing comma' => ["t={$t},v1={$sig},", SignatureVerificationException::MALFORMED_HEADER];
        yield 'empty key' => ["t={$t},={$sig}", SignatureVerificationException::MALFORMED_HEADER];
        yield 'two timestamps' => ["t={$t},t={$t},v1={$sig}", SignatureVerificationException::MALFORMED_HEADER];
        yield 'empty v1' => ["t={$t},v1=", SignatureVerificationException::MALFORMED_HEADER];
        yield 'missing t' => ["v1={$sig}", SignatureVerificationException::MISSING_TIMESTAMP];
        yield 'missing t, unknown scheme' => ["v0={$sig},v1={$sig}", SignatureVerificationException::MISSING_TIMESTAMP];
        yield 'empty t' => ["t=,v1={$sig}", SignatureVerificationException::INVALID_TIMESTAMP];
        yield 'non-numeric t' => ["t=abc,v1={$sig}", SignatureVerificationException::INVALID_TIMESTAMP];
        yield 'negative t' => ["t=-{$t},v1={$sig}", SignatureVerificationException::INVALID_TIMESTAMP];
        yield 'fractional t' => ["t={$t}.5,v1={$sig}", SignatureVerificationException::INVALID_TIMESTAMP];
        yield 'milliseconds overflow' => ['t=' . str_repeat('9', 30) . ",v1={$sig}", SignatureVerificationException::INVALID_TIMESTAMP];
        yield 'no v1' => ["t={$t}", SignatureVerificationException::MISSING_SIGNATURE];
        yield 'only unknown schemes' => ["t={$t},v0={$sig},v2={$sig}", SignatureVerificationException::MISSING_SIGNATURE];
        yield 'Stripe-style header name in value' => ["Webhook-Signature: t={$t},v1={$sig}", SignatureVerificationException::MISSING_TIMESTAMP];
    }

    #[DataProvider('malformedHeaderProvider')]
    public function testMalformedHeadersAreRejectedWithADistinctReason(string $header, string $reason): void
    {
        $e = self::expectFailure(fn() => Webhook::verifySignature(self::payload(), $header, self::SECRET, now: self::NOW));

        self::assertSame($reason, $e->reason);
    }

    /**
     * @return iterable<string, array{string|array<mixed>}>
     */
    public static function emptySecretProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'empty list' => [[]];
        yield 'list with an empty string' => [[self::SECRET, '']];
        yield 'list with a non-string' => [[self::SECRET, 42]];
    }

    /**
     * @param string|array<mixed> $secret
     */
    #[DataProvider('emptySecretProvider')]
    public function testEmptySecretIsRejected(string|array $secret): void
    {
        $payload = self::payload();
        $header = self::header(self::NOW, $payload, self::SECRET);

        // @phpstan-ignore argument.type (a caller can still pass anything at runtime)
        $e = self::expectFailure(fn() => Webhook::verifySignature($payload, $header, $secret, now: self::NOW));
        self::assertSame(SignatureVerificationException::EMPTY_SECRET, $e->reason);
    }

    public function testEmptyPayloadIsRejected(): void
    {
        $header = self::header(self::NOW, '', self::SECRET);

        $e = self::expectFailure(fn() => Webhook::verifySignature('', $header, self::SECRET, now: self::NOW));
        self::assertSame(SignatureVerificationException::EMPTY_PAYLOAD, $e->reason);
    }

    public function testEachReasonHasItsOwnMessage(): void
    {
        $messages = [];
        foreach (self::malformedHeaderProvider() as [$header, $reason]) {
            $messages[$reason] = self::expectFailure(fn() => Webhook::verifySignature(self::payload(), $header, self::SECRET, now: self::NOW))->getMessage();
        }
        $payload = self::payload();
        $messages['empty_secret'] = self::expectFailure(fn() => Webhook::verifySignature($payload, 't=1,v1=a', '', now: self::NOW))->getMessage();
        $messages['empty_payload'] = self::expectFailure(fn() => Webhook::verifySignature('', 't=1,v1=a', self::SECRET, now: self::NOW))->getMessage();
        $messages['no_match'] = self::expectFailure(fn() => Webhook::verifySignature($payload, 't=' . self::NOW . ',v1=a', self::SECRET, now: self::NOW))->getMessage();
        $messages['old'] = self::expectFailure(fn() => Webhook::verifySignature($payload, self::header(self::NOW - 999, $payload, self::SECRET), self::SECRET, now: self::NOW))->getMessage();
        $messages['future'] = self::expectFailure(fn() => Webhook::verifySignature($payload, self::header(self::NOW + 999, $payload, self::SECRET), self::SECRET, now: self::NOW))->getMessage();

        // 5 header reasons + secret, payload, mismatch, too old, too new.
        self::assertCount(10, $messages);
        self::assertSame($messages, array_unique($messages), 'every failure reason needs its own message');
        foreach ($messages as $message) {
            self::assertNotSame('', $message);
        }
    }

    public function testMessagesNeverLeakTheSecretOrTheExpectedSignature(): void
    {
        $payload = self::payload();
        $expected = Webhook::computeSignature(self::NOW, $payload, self::SECRET);
        $cases = [
            fn() => Webhook::verifySignature($payload, self::header(self::NOW, $payload, self::WRONG_SECRET), self::SECRET, now: self::NOW),
            fn() => Webhook::verifySignature($payload, self::header(self::NOW, $payload, self::WRONG_SECRET), [self::SECRET, self::OLD_SECRET], now: self::NOW),
            fn() => Webhook::verifySignature($payload, self::header(self::NOW - 999, $payload, self::SECRET), self::SECRET, now: self::NOW),
            fn() => Webhook::verifySignature($payload, 't=' . self::NOW, self::SECRET, now: self::NOW),
            fn() => Webhook::verifySignature($payload, 'garbage', self::SECRET, now: self::NOW),
            fn() => Webhook::verifySignature($payload, self::header(self::NOW, $payload, self::SECRET), [self::SECRET, ''], now: self::NOW),
        ];

        foreach ($cases as $case) {
            $message = self::expectFailure($case)->getMessage();
            foreach ([self::SECRET, self::OLD_SECRET, $expected, 'whsec_'] as $needle) {
                self::assertStringNotContainsString($needle, $message);
            }
        }
    }

    public function testTheExceptionFitsTheSdkHierarchy(): void
    {
        $e = self::expectFailure(fn() => Webhook::verifySignature(self::payload(), '', self::SECRET));

        self::assertInstanceOf(RoutableException::class, $e);
        self::assertInstanceOf(\UnexpectedValueException::class, $e);
    }

    // ── Payload parsing after a valid signature ──

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        yield 'not JSON' => ['not json'];
        yield 'truncated JSON' => ['{"id":"evt_1"'];
        yield 'JSON string' => ['"evt_1"'];
        yield 'JSON number' => ['42'];
        yield 'JSON list' => ['[1,2]'];
        yield 'JSON null' => ['null'];
        yield 'object missing fields' => ['{"id":"evt_1"}'];
    }

    #[DataProvider('invalidPayloadProvider')]
    public function testInvalidPayloadAfterAValidSignatureIsNotASignatureFailure(string $payload): void
    {
        $header = self::header(self::NOW, $payload, self::SECRET);

        try {
            Webhook::constructEvent($payload, $header, self::SECRET, now: self::NOW);
            self::fail('constructEvent accepted an invalid payload');
        } catch (\UnexpectedValueException $e) {
            self::assertNotInstanceOf(SignatureVerificationException::class, $e);
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function testConstructEventVerifiesBeforeParsing(): void
    {
        // A forged non-JSON body reports the signature, never a JSON error.
        $e = self::expectFailure(fn() => Webhook::constructEvent('not json', self::header(self::NOW, 'not json', self::WRONG_SECRET), self::SECRET, now: self::NOW));

        self::assertSame(SignatureVerificationException::NO_MATCHING_SIGNATURE, $e->reason);
    }

    // ── Event resource ──

    public function testEventFromTheFullFixture(): void
    {
        $payload = self::payload();
        $event = Webhook::constructEvent($payload, self::header(self::NOW, $payload, self::SECRET), self::SECRET, now: self::NOW);

        self::assertSame('evt_0123456789abcdefABCD', $event->id);
        self::assertSame('event', $event->object);
        self::assertSame('payment.succeeded', $event->type);
        self::assertSame('2026-10-07T12:00:00.123456+00:00', $event->createdAt->format('Y-m-d\TH:i:s.uP'));
        self::assertFalse($event->livemode);
        self::assertNotNull($event->dataObject, 'a webhook always carries its object');
        self::assertSame('pay_0123456789abcdefABCD', $event->dataObject['id']);
        self::assertSame(500, $event->dataObject['amount']);
        self::assertSame('payment', $event->dataObjectType());
        self::assertSame(json_decode($payload, true), $event->raw);
    }

    public function testEventFromMinimalData(): void
    {
        $event = Event::fromArray(self::minimalEvent());

        self::assertSame('evt_1', $event->id);
        self::assertTrue($event->livemode);
        self::assertSame('2026-10-07T12:00:00+00:00', $event->createdAt->format(DATE_ATOM));
        self::assertSame([], $event->dataObject);
        self::assertNull($event->dataObjectType());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function createdAtProvider(): iterable
    {
        yield 'Z' => ['2026-10-07T12:00:00Z', '2026-10-07T12:00:00.000000+00:00'];
        yield 'millis' => ['2026-10-07T12:00:00.5Z', '2026-10-07T12:00:00.500000+00:00'];
        yield 'nanos truncated' => ['2026-10-07T12:00:00.987654321Z', '2026-10-07T12:00:00.987654+00:00'];
        yield 'offset' => ['2026-10-07T14:00:00+02:00', '2026-10-07T14:00:00.000000+02:00'];
        yield 'lowercase t and z' => ['2026-10-07t12:00:00z', '2026-10-07T12:00:00.000000+00:00'];
    }

    #[DataProvider('createdAtProvider')]
    public function testEventCreatedAtFormats(string $createdAt, string $expected): void
    {
        $event = Event::fromArray(['created_at' => $createdAt] + self::minimalEvent());

        self::assertSame($expected, $event->createdAt->format('Y-m-d\TH:i:s.uP'));
    }

    public function testUnknownTypesAndFieldsAreKept(): void
    {
        $data = self::minimalEvent();
        $data['type'] = 'payment.brand_new_type';
        $data['api_version'] = '2027-01-01';
        $data['data']['previous_attributes'] = ['status' => 'processing'];
        $event = Event::fromArray($data);

        self::assertSame('payment.brand_new_type', $event->type);
        self::assertSame('2027-01-01', $event->raw['api_version']);
        self::assertSame($data, $event->raw);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidEventProvider(): iterable
    {
        $valid = self::minimalEvent();
        foreach (['id', 'object', 'type', 'created_at', 'livemode', 'data'] as $field) {
            $missing = $valid;
            unset($missing[$field]);
            yield "missing {$field}" => [$missing, $field];
        }
        yield 'id not a string' => [['id' => 1] + $valid, 'id'];
        yield 'empty id' => [['id' => ''] + $valid, 'id'];
        yield 'object not event' => [['object' => 'payment'] + $valid, 'object'];
        yield 'type not a string' => [['type' => ['payment']] + $valid, 'type'];
        yield 'empty type' => [['type' => ''] + $valid, 'type'];
        yield 'created_at a number' => [['created_at' => 1759320000] + $valid, 'created_at'];
        yield 'created_at not a date' => [['created_at' => 'yesterday'] + $valid, 'created_at'];
        yield 'created_at without zone' => [['created_at' => '2026-10-07T12:00:00'] + $valid, 'created_at'];
        yield 'created_at bad month' => [['created_at' => '2026-13-07T12:00:00Z'] + $valid, 'created_at'];
        yield 'livemode a string' => [['livemode' => 'true'] + $valid, 'livemode'];
        yield 'livemode null' => [['livemode' => null] + $valid, 'livemode'];
        yield 'data a string' => [['data' => 'x'] + $valid, 'data'];
        yield 'data without object' => [['data' => []] + $valid, 'data.object'];
        yield 'data.object a string' => [['data' => ['object' => 'pay_1']] + $valid, 'data.object'];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('invalidEventProvider')]
    public function testInvalidEventIsRejectedNamingTheField(array $data, string $field): void
    {
        try {
            Event::fromArray($data);
            self::fail('Event::fromArray accepted invalid data');
        } catch (\UnexpectedValueException $e) {
            self::assertNotInstanceOf(SignatureVerificationException::class, $e);
            self::assertStringContainsString("\"{$field}\"", $e->getMessage());
        }
    }

    // ── Helpers ──

    private static function payload(): string
    {
        $payload = file_get_contents(__DIR__ . '/Fixtures/webhook/payment_succeeded.json');
        self::assertIsString($payload);

        return $payload;
    }

    /**
     * Builds the header the way the server does (current secret first), independently of Webhook.
     */
    private static function header(int $timestamp, string $payload, string ...$secrets): string
    {
        $header = "t={$timestamp}";
        foreach ($secrets as $secret) {
            $header .= ',v1=' . hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
        }

        return $header;
    }

    /**
     * @return array{id: string, object: string, type: string, created_at: string, livemode: bool, data: array{object: array<mixed>}}
     */
    private static function minimalEvent(): array
    {
        return [
            'id' => 'evt_1',
            'object' => 'event',
            'type' => 'customer.created',
            'created_at' => '2026-10-07T12:00:00Z',
            'livemode' => true,
            'data' => ['object' => []],
        ];
    }

    private static function expectFailure(callable $call): SignatureVerificationException
    {
        try {
            $call();
        } catch (SignatureVerificationException $e) {
            return $e;
        }
        self::fail('expected a SignatureVerificationException');
    }
}

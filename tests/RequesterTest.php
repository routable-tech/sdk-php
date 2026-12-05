<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Exception\ApiErrorException;
use Routable\Exception\ApiException;
use Routable\Exception\ConflictException;
use Routable\Exception\IdempotencyException;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\RateLimitException;
use Routable\Exception\TransportException;
use Routable\Exception\UnexpectedValueException;
use Routable\Http\Response;
use Routable\Internal\Requester;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\FakeHttpClient;
use Routable\Tests\Support\Fixture;

/**
 * Idempotency keys, retries and response decoding, through the public client.
 */
final class RequesterTest extends ApiTestCase
{
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    // ── Idempotency ──────────────────────────────────────────────────────────

    public function testPostGetsARandomUuidV4KeyByDefault(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));
        $this->http->queueJson(201, Fixture::json('payment_created'));
        $this->routable->payments->create(['amount' => 4999, 'currency' => 'EUR', 'return_url' => 'https://shop.example.com/r']);
        $this->routable->payments->create(['amount' => 4999, 'currency' => 'EUR', 'return_url' => 'https://shop.example.com/r']);

        $first = $this->http->requests[0]->header('Idempotency-Key');
        $second = $this->http->requests[1]->header('Idempotency-Key');
        self::assertIsString($first);
        self::assertIsString($second);
        self::assertMatchesRegularExpression(self::UUID_V4, $first);
        self::assertMatchesRegularExpression(self::UUID_V4, $second);
        self::assertNotSame($first, $second, 'a new key per call');
    }

    public function testExplicitKeyIsSent(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));
        $this->routable->payments->create(['amount' => 4999, 'currency' => 'EUR'], 'order-1001-attempt-1');

        self::assertSame('order-1001-attempt-1', $this->http->lastRequest()->header('Idempotency-Key'));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function keysAcrossRetries(): iterable
    {
        yield 'generated key' => [null];
        yield 'explicit key' => ['order-1001'];
    }

    #[DataProvider('keysAcrossRetries')]
    public function testTheSameKeyIsSentOnEveryRetry(?string $key): void
    {
        $this->http->queueTransportError();
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $this->routable->payments->create(['amount' => 4999, 'currency' => 'EUR'], $key);

        self::assertCount(3, $this->http->requests);
        $keys = array_unique(array_map(static fn($r) => $r->header('Idempotency-Key'), $this->http->requests));
        self::assertCount(1, $keys);
        if ($key !== null) {
            self::assertSame([$key], $keys);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeys(): iterable
    {
        yield 'too short' => ['1234567'];
        yield 'too long' => [str_repeat('k', 256)];
        yield 'space' => ['order 1001 x'];
        yield 'non-ASCII' => ['commande-é-1001'];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedKeys')]
    public function testMalformedKeyIsRefusedBeforeSending(string $key): void
    {
        try {
            $this->routable->payments->cancel('pay_123', $key);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('8 to 255 visible ASCII', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }

    public function testBoundaryKeyLengthsAreAccepted(): void
    {
        $this->http->queueJson(202, Fixture::json('payment_minimal'));
        $this->http->queueJson(202, Fixture::json('payment_minimal'));
        $this->routable->payments->cancel('pay_123', '12345678');
        $this->routable->payments->cancel('pay_123', str_repeat('~', 255));

        self::assertCount(2, $this->http->requests);
    }

    public function testUuid4(): void
    {
        $uuids = [];
        for ($i = 0; $i < 50; ++$i) {
            $uuids[] = Requester::uuid4();
        }
        foreach ($uuids as $uuid) {
            self::assertMatchesRegularExpression(self::UUID_V4, $uuid);
        }
        self::assertCount(50, array_unique($uuids));
    }

    // ── Retries ──────────────────────────────────────────────────────────────

    /**
     * Each case: the responses before the final success (or failure), whether they are retried, and what a
     * non-retried response throws.
     *
     * @return iterable<string, array{\Closure(FakeHttpClient): FakeHttpClient, bool, class-string<\Throwable>|null}>
     */
    public static function retryMatrix(): iterable
    {
        yield '500' => [static fn(FakeHttpClient $h) => $h->queueError(500, 'api_error', 'internal_error'), true, null];
        yield '502 HTML from a proxy' => [static fn(FakeHttpClient $h) => $h->queue(new Response(502, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>')), true, null];
        yield '503 empty body' => [static fn(FakeHttpClient $h) => $h->queue(new Response(503)), true, null];
        yield '429' => [static fn(FakeHttpClient $h) => $h->queueError(429, 'rate_limit_error', 'rate_limited'), true, null];
        yield '409 payment_busy' => [static fn(FakeHttpClient $h) => $h->queueError(409, 'conflict_error', 'payment_busy'), true, null];
        yield '409 idempotency_key_in_use' => [static fn(FakeHttpClient $h) => $h->queueError(409, 'idempotency_error', 'idempotency_key_in_use'), true, null];
        yield 'transport error' => [static fn(FakeHttpClient $h) => $h->queueTransportError(), true, null];
        yield '409 payment_unexpected_state' => [static fn(FakeHttpClient $h) => $h->queueError(409, 'conflict_error', 'payment_unexpected_state'), false, ConflictException::class];
        yield '409 operation_in_progress' => [static fn(FakeHttpClient $h) => $h->queueError(409, 'invalid_request_error', 'operation_in_progress'), false, ConflictException::class];
        yield '409 idempotency_key_reused' => [static fn(FakeHttpClient $h) => $h->queueError(409, 'idempotency_error', 'idempotency_key_reused'), false, IdempotencyException::class];
        yield '400' => [static fn(FakeHttpClient $h) => $h->queueError(400, 'invalid_request_error', 'invalid_request', 'amount'), false, InvalidRequestException::class];
        yield '422' => [static fn(FakeHttpClient $h) => $h->queueError(422, 'invalid_request_error', 'invalid_amount', 'amount'), false, InvalidRequestException::class];
        yield '404' => [static fn(FakeHttpClient $h) => $h->queueError(404, 'not_found_error', 'resource_missing'), false, NotFoundException::class];
    }

    /**
     * @param \Closure(FakeHttpClient): FakeHttpClient $queueFailure
     * @param class-string<\Throwable>|null            $throws
     */
    #[DataProvider('retryMatrix')]
    public function testRetryMatrix(\Closure $queueFailure, bool $retried, ?string $throws): void
    {
        $queueFailure($this->http);
        $this->http->queueJson(202, Fixture::json('payment_minimal'));

        if ($retried) {
            $payment = $this->routable->payments->capture('pay_123');
            self::assertSame('pay_Min1mal000000000', $payment->id);
            self::assertCount(2, $this->http->requests);
            self::assertCount(1, $this->sleeper->sleeps);
        } else {
            self::assertNotNull($throws);
            try {
                $this->routable->payments->capture('pay_123');
                self::fail('Expected ' . $throws);
            } catch (\Throwable $e) {
                self::assertInstanceOf($throws, $e);
            }
            self::assertCount(1, $this->http->requests, 'not retried');
            self::assertSame([], $this->sleeper->sleeps);
            self::assertSame(1, $this->http->pending());
        }
    }

    /**
     * @param \Closure(FakeHttpClient): FakeHttpClient $queueFailure
     * @param class-string<\Throwable>|null            $throws
     */
    #[DataProvider('retryMatrix')]
    public function testGetsAreRetriedTheSameWay(\Closure $queueFailure, bool $retried, ?string $throws): void
    {
        $queueFailure($this->http);
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        if ($retried) {
            $this->routable->payments->retrieve('pay_123');
            self::assertCount(2, $this->http->requests);
        } else {
            self::assertNotNull($throws);
            $this->expectException($throws);
            $this->routable->payments->retrieve('pay_123');
        }
    }

    public function testGivesUpAfterMaxRetriesAndThrowsTheLastError(): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueError(502, 'api_error', 'bad_gateway');
        $this->http->queueError(503, 'api_error', 'unavailable');

        try {
            $this->routable->payments->retrieve('pay_123');
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException $e) {
            self::assertSame(503, $e->httpStatus);
            self::assertSame('unavailable', $e->errorCode);
        }
        self::assertCount(3, $this->http->requests, '1 try + 2 retries by default');
        self::assertCount(2, $this->sleeper->sleeps);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function maxRetries(): iterable
    {
        yield 'none' => [0];
        yield 'one' => [1];
        yield 'five' => [5];
    }

    #[DataProvider('maxRetries')]
    public function testMaxRetriesIsHonoured(int $maxRetries): void
    {
        for ($i = 0; $i <= $maxRetries; ++$i) {
            $this->http->queueTransportError('timeout ' . $i);
        }

        try {
            $this->client(['max_retries' => $maxRetries])->payments->retrieve('pay_123');
            self::fail('Expected a TransportException.');
        } catch (TransportException $e) {
            self::assertSame('timeout ' . $maxRetries, $e->getMessage(), 'the last error is thrown');
        }
        self::assertCount($maxRetries + 1, $this->http->requests);
        self::assertCount($maxRetries, $this->sleeper->sleeps);
        self::assertSame(0, $this->http->pending());
    }

    public function testBackoffIsExponentialWithJitterAndCapped(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->http->queueError(500, 'api_error', 'internal_error');
        }
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->client(['max_retries' => 7])->payments->retrieve('pay_123');

        self::assertCount(7, $this->sleeper->sleeps);
        foreach ($this->sleeper->sleeps as $retry => $seconds) {
            $full = min(Requester::MAX_DELAY, Requester::BASE_DELAY * 2 ** $retry);
            self::assertGreaterThanOrEqual($full / 2, $seconds, 'retry ' . $retry);
            self::assertLessThanOrEqual($full, $seconds, 'retry ' . $retry);
        }
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function retryAfterResponses(): iterable
    {
        yield '429' => [429, 'rate_limit_error', 'rate_limited'];
        yield '409 payment_busy' => [409, 'conflict_error', 'payment_busy'];
        yield '503' => [503, 'api_error', 'unavailable'];
    }

    #[DataProvider('retryAfterResponses')]
    public function testRetryAfterIsHonoured(int $status, string $type, string $code): void
    {
        $this->http->queueError($status, $type, $code, null, ['Retry-After' => '3']);
        $this->http->queueError($status, $type, $code, null, ['Retry-After' => '0']);
        $this->http->queueJson(202, Fixture::json('payment_minimal'));

        $this->routable->payments->cancel('pay_123');

        self::assertSame([3.0, 0.0], $this->sleeper->sleeps);
    }

    public function testRetryAfterLongerThanTheCapIsNotWaitedFor(): void
    {
        $this->http->queueError(429, 'rate_limit_error', 'rate_limited', null, ['Retry-After' => '30']);

        try {
            $this->routable->payments->retrieve('pay_123');
            self::fail('Expected a RateLimitException.');
        } catch (RateLimitException $e) {
            self::assertSame(30, $e->retryAfter);
        }
        self::assertSame([], $this->sleeper->sleeps);
        self::assertCount(1, $this->http->requests);
    }

    public function testUnusableRetryAfterFallsBackToBackoff(): void
    {
        $this->http->queueError(429, 'rate_limit_error', 'rate_limited', null, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']);
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->routable->payments->retrieve('pay_123');

        self::assertCount(1, $this->sleeper->sleeps);
        self::assertGreaterThanOrEqual(Requester::BASE_DELAY / 2, $this->sleeper->sleeps[0]);
        self::assertLessThanOrEqual(Requester::BASE_DELAY, $this->sleeper->sleeps[0]);
    }

    // ── Response decoding ────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function unreadableSuccessBodies(): iterable
    {
        yield 'not JSON' => ['<html>OK</html>', 'the body is not valid JSON'];
        yield 'truncated JSON' => ['{"id": "pay_', 'the body is not valid JSON'];
        yield 'a JSON list' => ['[1, 2]', 'the body is not a JSON object'];
        yield 'a JSON string' => ['"ok"', 'the body is not a JSON object'];
    }

    /**
     * @param non-empty-string $problem
     */
    #[DataProvider('unreadableSuccessBodies')]
    public function testUnreadableSuccessBodyThrows(string $body, string $problem): void
    {
        $this->http->queue(new Response(200, [], $body));

        try {
            $this->routable->payments->retrieve('pay_123');
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertNull($e->field);
            self::assertStringStartsWith($problem, $e->problem);
        }
        self::assertCount(1, $this->http->requests, 'a 2xx is never retried');
    }

    public function testErrorStatusesAreApiExceptions(): void
    {
        $this->http->queue(new Response(301, ['Location' => 'https://elsewhere.example'], ''));

        $this->expectException(ApiException::class);
        $this->routable->payments->retrieve('pay_123');
    }
}

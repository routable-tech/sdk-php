<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Exception\ApiErrorException;
use Routable\Exception\ApiException;
use Routable\Exception\AuthenticationException;
use Routable\Exception\ConflictException;
use Routable\Exception\IdempotencyException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\PermissionException;
use Routable\Exception\RateLimitException;
use Routable\Exception\RoutableException;
use Routable\Http\Response;
use Routable\Tests\Support\ApiTestCase;

final class ErrorMappingTest extends ApiTestCase
{
    /**
     * Every `error.type` of the openapi's `ErrorResponse`, with a status and code it comes with.
     *
     * @return iterable<string, array{string, int, string, class-string<ApiException>}>
     */
    public static function errorTypes(): iterable
    {
        yield 'invalid_request_error 400' => ['invalid_request_error', 400, 'unknown_parameter', InvalidRequestException::class];
        yield 'invalid_request_error 422' => ['invalid_request_error', 422, 'invalid_amount', InvalidRequestException::class];
        yield 'invalid_request_error 501' => ['invalid_request_error', 501, 'not_implemented', InvalidRequestException::class];
        yield 'authentication_error' => ['authentication_error', 401, 'api_key_invalid', AuthenticationException::class];
        yield 'permission_error' => ['permission_error', 403, 'ip_not_allowed', PermissionException::class];
        yield 'not_found_error' => ['not_found_error', 404, 'resource_missing', NotFoundException::class];
        yield 'conflict_error' => ['conflict_error', 409, 'payment_unexpected_state', ConflictException::class];
        yield 'conflict_error operation_in_progress' => ['conflict_error', 409, 'operation_in_progress', ConflictException::class];
        yield 'idempotency_error' => ['idempotency_error', 409, 'idempotency_key_reused', IdempotencyException::class];
        yield 'rate_limit_error' => ['rate_limit_error', 429, 'rate_limited', RateLimitException::class];
        yield 'api_error' => ['api_error', 500, 'internal_error', ApiErrorException::class];
        yield 'unknown type' => ['teapot_error', 418, 'short_and_stout', ApiErrorException::class];
    }

    /**
     * @param class-string<ApiException> $class
     */
    #[DataProvider('errorTypes')]
    public function testErrorTypeMapsToItsException(string $type, int $status, string $code, string $class): void
    {
        $this->http->queueError($status, $type, $code, 'amount', ['Retry-After' => '60']);

        try {
            $this->client(['max_retries' => 0])->payments->create(['amount' => 0, 'currency' => 'EUR']);
            self::fail('Expected ' . $class);
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertInstanceOf(RoutableException::class, $e);
            self::assertSame($status, $e->httpStatus);
            self::assertSame($status, $e->getCode());
            self::assertSame($type, $e->errorType);
            self::assertSame($code, $e->errorCode);
            self::assertSame('amount', $e->param);
            self::assertSame('Fake ' . $code . '.', $e->getMessage());
            self::assertSame('req_err0000000000000000000000', $e->requestId);
            self::assertSame('60', $e->headers['retry-after']);
            self::assertStringContainsString('"code":"' . $code . '"', $e->body);
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage() . $e->body . print_r($e->headers, true));
        }
    }

    /**
     * The API sends its 404s and 409s typed `invalid_request_error`: the status and code pick the exception (SDK-1).
     *
     * @return iterable<string, array{int, string, class-string<ApiException>}>
     */
    public static function apiShapes(): iterable
    {
        yield '404 resource_missing' => [404, 'resource_missing', NotFoundException::class];
        yield '409 payment_busy' => [409, 'payment_busy', ConflictException::class];
        yield '409 payment_unexpected_state' => [409, 'payment_unexpected_state', ConflictException::class];
        // SDK-101: a capture or cancel already on its way, as the API sends it.
        yield '409 operation_in_progress' => [409, 'operation_in_progress', ConflictException::class];
        yield '409 idempotency_key_in_use' => [409, 'idempotency_key_in_use', IdempotencyException::class];
        yield '409 idempotency_key_reused' => [409, 'idempotency_key_reused', IdempotencyException::class];
        yield '400 stays invalid' => [400, 'parameter_missing', InvalidRequestException::class];
        yield '422 stays invalid' => [422, 'invalid_amount', InvalidRequestException::class];
    }

    /**
     * @param class-string<ApiException> $class
     */
    #[DataProvider('apiShapes')]
    public function testStatusPicksTheExceptionForTheApisShapes(int $status, string $code, string $class): void
    {
        $this->http->queueError($status, 'invalid_request_error', $code);

        try {
            $this->client(['max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected ' . $class);
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame('invalid_request_error', $e->errorType);
            self::assertSame($code, $e->errorCode);
        }
    }

    public function testRateLimitExceptionCarriesRetryAfter(): void
    {
        $this->http->queueError(429, 'rate_limit_error', 'rate_limited', null, ['Retry-After' => '12']);

        try {
            $this->client(['max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected a RateLimitException.');
        } catch (RateLimitException $e) {
            self::assertSame(12, $e->retryAfter);
            self::assertNull($e->param);
        }
    }

    public function testRateLimitExceptionWithoutRetryAfter(): void
    {
        $this->http->queueError(429, 'rate_limit_error', 'rate_limited');

        try {
            $this->client(['max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected a RateLimitException.');
        } catch (RateLimitException $e) {
            self::assertNull($e->retryAfter);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedErrorBodies(): iterable
    {
        yield 'HTML' => ['<html><body>Bad gateway</body></html>'];
        yield 'empty' => [''];
        yield 'JSON without error' => ['{"message": "nope"}'];
        yield 'error not an object' => ['{"error": "nope"}'];
        yield 'error with wrong types' => ['{"error": {"type": 1, "code": [], "message": null}}'];
        yield 'JSON list' => ['[]'];
    }

    #[DataProvider('malformedErrorBodies')]
    public function testMalformedErrorBodyIsAnApiErrorException(string $body): void
    {
        $this->http->queue(new Response(400, ['Request-Id' => 'req_fromHeader00000000000000'], $body));

        try {
            $this->routable->payments->retrieve('pay_123');
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException $e) {
            self::assertSame(400, $e->httpStatus);
            self::assertNull($e->errorType);
            self::assertNull($e->errorCode);
            self::assertNull($e->param);
            self::assertSame('req_fromHeader00000000000000', $e->requestId, 'falls back to the Request-Id header');
            self::assertSame('The Routable API answered HTTP 400 with an unreadable error body.', $e->getMessage());
            self::assertSame($body, $e->body);
        }
    }

    public function testUnparsable429IsAnApiErrorException(): void
    {
        $this->http->queue(new Response(429, ['Retry-After' => '1'], 'Too Many Requests'));

        try {
            $this->client(['max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException $e) {
            self::assertSame(429, $e->httpStatus);
        }
    }

    public function testBodyRequestIdWinsOverTheHeader(): void
    {
        $this->http->queueJson(404, ['error' => ['type' => 'not_found_error', 'code' => 'resource_missing', 'message' => 'No such payment.', 'request_id' => 'req_body']], ['Request-Id' => 'req_header']);

        try {
            $this->routable->payments->retrieve('pay_123');
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException $e) {
            self::assertSame('req_body', $e->requestId);
            self::assertSame('No such payment.', $e->getMessage());
        }
    }
}

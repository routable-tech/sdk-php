<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Exception\ApiErrorException;
use Routable\Exception\ApiException;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Exception\NotFoundException;
use Routable\Exception\RateLimitException;
use Routable\Exception\RoutableException;
use Routable\Exception\TransportException;
use Routable\Exception\UnexpectedValueException;
use Routable\Http\HttpClient;
use Routable\Http\Request;
use Routable\Http\Response;
use Routable\Log\LogEvent;
use Routable\Log\LogEventType;
use Routable\Log\Logger;
use Routable\Log\LogSanitizer;
use Routable\RoutableClient;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\FakeHttpClient;
use Routable\Tests\Support\Fixture;
use Routable\Tests\Support\RecordingLogger;

/**
 * The `logger` option, through the public client: what's logged per attempt, what never is, and that a logger can't
 * change a result.
 */
final class LoggingTest extends ApiTestCase
{
    private RecordingLogger $logger;

    private RoutableClient $logged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new RecordingLogger();
        $this->logged = $this->client(['logger' => $this->logger]);
    }

    // ── The option ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badLoggers(): iterable
    {
        yield 'a string' => ['error_log'];
        yield 'a closure' => [static fn() => null];
        yield 'an object' => [new \stdClass()];
    }

    #[DataProvider('badLoggers')]
    public function testABadLoggerIsRefused(mixed $logger): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('`logger` must implement ' . Logger::class);

        $this->client(['logger' => $logger]);
    }

    public function testLoggerIsAKnownOptionAndTheSleeperStaysUnlisted(): void
    {
        try {
            $this->client(['nope' => 1]);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('logger', $e->getMessage());
            self::assertStringNotContainsString('sleeper', $e->getMessage());
        }
    }

    public function testNoLoggerStillWorks(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        self::assertSame('pay_Min1mal000000000', $this->routable->payments->retrieve('pay_123')->id);
        self::assertSame([], $this->logger->events);
    }

    // ── Events per attempt ───────────────────────────────────────────────────

    public function testASuccessIsARequestThenAResponse(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->logged->payments->retrieve('pay_123');

        self::assertSame(['request:1', 'response:1'], $this->logger->sequence());
        [$request, $response] = $this->logger->events;

        self::assertSame(LogEventType::Request, $request->type);
        self::assertSame('GET', $request->method);
        self::assertSame('/v1/payments/pay_123', $request->path);
        self::assertSame(1, $request->attempt);
        self::assertNull($request->status);
        self::assertNull($request->durationMs);
        self::assertNull($request->requestId);
        self::assertNull($request->errorType);
        self::assertNull($request->errorCode);
        self::assertFalse($request->willRetry);
        self::assertNull($request->body);

        self::assertSame(LogEventType::Response, $response->type);
        self::assertSame('GET', $response->method);
        self::assertSame('/v1/payments/pay_123', $response->path);
        self::assertSame(200, $response->status);
        self::assertIsInt($response->durationMs);
        self::assertGreaterThanOrEqual(0, $response->durationMs);
        self::assertSame('req_fake000000000000000000000', $response->requestId);
        self::assertNull($response->errorType);
        self::assertNull($response->errorCode);
        self::assertFalse($response->willRetry);
        self::assertIsArray($response->body);
        self::assertSame('pay_Min1mal000000000', $response->body['id']);
    }

    public function testEveryRetryIsItsOwnAttempt(): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueTransportError();
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->logged->payments->retrieve('pay_123');

        self::assertSame(['request:1', 'error:1', 'request:2', 'error:2', 'request:3', 'response:3'], $this->logger->sequence());

        $first = $this->logger->events[1];
        self::assertSame(500, $first->status);
        self::assertSame('api_error', $first->errorType);
        self::assertSame('internal_error', $first->errorCode);
        self::assertSame('req_err0000000000000000000000', $first->requestId);
        self::assertTrue($first->willRetry);

        $second = $this->logger->events[3];
        self::assertNull($second->status);
        self::assertSame('transport_error', $second->errorType);
        self::assertTrue($second->willRetry);
        self::assertNull($second->requestId);
        self::assertNull($second->body);
    }

    public function testTheLastFailureSaysItWontRetry(): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueError(502, 'api_error', 'bad_gateway');
        $this->http->queueError(503, 'api_error', 'unavailable');

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException) {
        }

        self::assertSame(['request:1', 'error:1', 'request:2', 'error:2', 'request:3', 'error:3'], $this->logger->sequence());
        self::assertTrue($this->logger->events[1]->willRetry);
        self::assertTrue($this->logger->events[3]->willRetry);
        self::assertFalse($this->logger->last()->willRetry);
        self::assertSame('unavailable', $this->logger->last()->errorCode);
    }

    public function testATransportFailureHasNoStatusAndKeepsTheErrno(): void
    {
        $this->http->queue(new TransportException('curl error 28 at https://api.example.com/v1/payments?email=LEAK', 28));

        try {
            $this->client(['logger' => $this->logger, 'max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected a TransportException.');
        } catch (TransportException) {
        }

        $event = $this->logger->last();
        self::assertSame(LogEventType::Error, $event->type);
        self::assertNull($event->status);
        self::assertSame('transport_error', $event->errorType);
        self::assertSame('28', $event->errorCode);
        self::assertIsInt($event->durationMs);
        self::assertFalse($event->willRetry);
        self::assertStringNotContainsString('LEAK', $this->logger->text());
    }

    public function testATransportFailureWithoutAnErrnoHasNoCode(): void
    {
        $this->http->queueTransportError();

        try {
            $this->client(['logger' => $this->logger, 'max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected a TransportException.');
        } catch (TransportException) {
        }

        self::assertNull($this->logger->last()->errorCode);
    }

    public function testAnotherFailureOfTheHttpClientIsLoggedAndRethrown(): void
    {
        $client = new RoutableClient(self::API_KEY, ['base_url' => self::BASE_URL, 'logger' => $this->logger, 'sleeper' => $this->sleeper, 'http_client' => new class implements HttpClient {
            public function send(Request $request): Response
            {
                throw new \LogicException('LEAK');
            }
        }]);

        try {
            $client->payments->retrieve('pay_123');
            self::fail('Expected a LogicException.');
        } catch (\LogicException $e) {
            self::assertSame('LEAK', $e->getMessage());
        }

        self::assertSame(['request:1', 'error:1'], $this->logger->sequence());
        self::assertSame('http_client_error', $this->logger->last()->errorType);
        self::assertFalse($this->logger->last()->willRetry);
        self::assertStringNotContainsString('LEAK', $this->logger->text());
    }

    /**
     * Every outcome the Requester can have, as the final event.
     *
     * @return iterable<string, array{Response, int, string|null, string|null, bool}>
     */
    public static function failures(): iterable
    {
        $json = static fn(string $type, string $code): string => json_encode(['error' => ['type' => $type, 'code' => $code, 'request_id' => 'req_x']], \JSON_THROW_ON_ERROR);

        yield '400' => [new Response(400, [], $json('invalid_request_error', 'invalid_amount')), 400, 'invalid_request_error', 'invalid_amount', false];
        yield '401' => [new Response(401, [], $json('authentication_error', 'key_revoked')), 401, 'authentication_error', 'key_revoked', false];
        yield '403' => [new Response(403, [], $json('permission_error', 'account_suspended')), 403, 'permission_error', 'account_suspended', false];
        yield '404' => [new Response(404, [], $json('not_found_error', 'resource_missing')), 404, 'not_found_error', 'resource_missing', false];
        yield '409' => [new Response(409, [], $json('conflict_error', 'payment_unexpected_state')), 409, 'conflict_error', 'payment_unexpected_state', false];
        yield '301 without a body' => [new Response(301, ['Location' => 'https://elsewhere.example/LEAK']), 301, null, null, false];
        yield '400 HTML from a proxy' => [new Response(400, [], '<html>LEAK</html>'), 400, null, null, false];
    }

    #[DataProvider('failures')]
    public function testFinalErrors(Response $response, int $status, ?string $type, ?string $code, bool $willRetry): void
    {
        $this->http->queue($response);

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected an exception.');
        } catch (ApiException) {
        }

        $event = $this->logger->last();
        self::assertSame(LogEventType::Error, $event->type);
        self::assertSame($status, $event->status);
        self::assertSame($type, $event->errorType);
        self::assertSame($code, $event->errorCode);
        self::assertSame($willRetry, $event->willRetry);
        self::assertStringNotContainsString('LEAK', $this->logger->text());
    }

    public function testARetryAfterTooLongToWaitForIsFinal(): void
    {
        $this->http->queueError(429, 'rate_limit_error', 'rate_limited', null, ['Retry-After' => '30']);

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected a RateLimitException.');
        } catch (RateLimitException) {
        }

        self::assertFalse($this->logger->last()->willRetry);
    }

    public function testAnUnreadableSuccessIsAnError(): void
    {
        $this->http->queue(new Response(200, ['Request-Id' => 'req_1'], '<html>LEAK</html>'));

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException) {
        }

        $event = $this->logger->last();
        self::assertSame(LogEventType::Error, $event->type);
        self::assertSame(200, $event->status);
        self::assertSame('unexpected_response', $event->errorType);
        self::assertSame('req_1', $event->requestId);
        self::assertFalse($event->willRetry);
        self::assertSame(['body' => '[removed]'], $event->body);
        self::assertStringNotContainsString('LEAK', $this->logger->text());
    }

    public function testARawSuccessLogsNoBody(): void
    {
        $this->http->queue(new Response(200, ['Content-Type' => 'image/png'], "\x89PNG LEAK"));

        $this->logged->checkoutBrands->retrieveLogo('cb_1');

        self::assertSame(['request:1', 'response:1'], $this->logger->sequence());
        self::assertSame('/v1/checkout-brands/cb_1/logo/light', $this->logger->last()->path);
        self::assertNull($this->logger->last()->body);
    }

    public function testARawFailureLogsItsError(): void
    {
        $this->http->queueError(404, 'invalid_request_error', 'resource_missing');

        try {
            $this->logged->checkoutBrands->retrieveLogo('cb_1');
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException) {
        }

        self::assertSame('resource_missing', $this->logger->last()->errorCode);
    }

    public function testAnEmptySuccessIsAResponse(): void
    {
        $this->http->queue(new Response(204));

        $this->logged->customers->removeCard('cus_1', 'tok_abc');

        self::assertSame(LogEventType::Response, $this->logger->last()->type);
        self::assertNull($this->logger->last()->body);
    }

    // ── Request IDs ──────────────────────────────────────────────────────────

    public function testTheRequestIdOfTheErrorBodyWinsOverTheHeader(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException $e) {
            self::assertSame($e->requestId, $this->logger->last()->requestId);
        }
        self::assertSame('req_err0000000000000000000000', $this->logger->last()->requestId);
    }

    public function testAHostileHeaderCantInjectALine(): void
    {
        $this->http->queue(new Response(200, ['Request-Id' => "req_1\nlevel=error"], Fixture::raw('payment_minimal')));

        $this->logged->payments->retrieve('pay_123');

        self::assertSame('[removed]', $this->logger->last()->requestId);
    }

    // ── Paths ────────────────────────────────────────────────────────────────

    public function testThePathHasNoQueryString(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        $this->logged->paymentLinks->list(['q' => 'jane@example.com', 'status' => 'active']);

        self::assertStringContainsString('jane', (string) parse_url($this->http->lastRequest()->url, \PHP_URL_QUERY));
        self::assertSame('/v1/payment-links', $this->logger->last()->path);
        self::assertStringNotContainsString('jane', $this->logger->text());
    }

    public function testCardTokensInThePathAreRemoved(): void
    {
        $this->http->queueJson(200, Fixture::json('card_vaulted'));
        $this->http->queue(new Response(204));

        $this->logged->cards->retrieve('tok_3hT8sK1mQ9wZ2xC4vB7nL0');
        $this->logged->customers->removeCard('cus_7Lp3', 'tok_3hT8sK1mQ9wZ2xC4vB7nL0');

        self::assertSame('/v1/cards/[removed]', $this->logger->events[0]->path);
        self::assertSame('/v1/customers/cus_7Lp3/cards/[removed]', $this->logger->last()->path);
        self::assertStringNotContainsString('tok_3hT8', $this->logger->text());
    }

    public function testACustomBaseUrlKeepsItsPathButNotItsCredentials(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->client(['logger' => $this->logger, 'base_url' => 'https://user:LEAK@gw.example.com/proxy/v1'])->payments->retrieve('pay_1');

        self::assertSame('/proxy/v1/payments/pay_1', $this->logger->last()->path);
        self::assertStringNotContainsString('LEAK', $this->logger->text());
        self::assertStringNotContainsString('gw.example.com', $this->logger->text());
    }

    // ── Bodies ───────────────────────────────────────────────────────────────

    public function testARequestBodyIsCleaned(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $this->logged->payments->create([
            'amount' => 4999,
            'currency' => 'EUR',
            'customer' => ['id' => 'cus_1', 'email' => 'jane@example.com', 'name' => 'Jane Doe', 'phone' => '+447911123456', 'metadata' => ['note' => 'Jane']],
            'return_url' => 'https://shop.example.com/return',
            'metadata' => ['order_id' => '1001'],
        ]);

        self::assertSame(
            [
                'amount' => 4999,
                'currency' => 'EUR',
                'customer' => ['id' => 'cus_1', 'email' => '[removed]', 'name' => '[removed]', 'phone' => '[removed]', 'metadata' => '[removed]'],
                'return_url' => '[removed]',
                'metadata' => '[removed]',
            ],
            $this->logger->events[0]->body,
        );
    }

    public function testAnErrorBodyKeepsItsCodesAndLosesItsMessage(): void
    {
        $this->http->queueJson(422, ['error' => ['type' => 'invalid_request_error', 'code' => 'invalid_amount', 'param' => 'amount', 'message' => 'LEAK', 'request_id' => 'req_1']]);

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected an exception.');
        } catch (InvalidRequestException) {
        }

        self::assertSame(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'invalid_amount', 'param' => 'amount', 'message' => '[removed]', 'request_id' => 'req_1']],
            $this->logger->last()->body,
        );
    }

    // ── Leak sweeps ──────────────────────────────────────────────────────────

    /**
     * Values from the fixtures and from a dirty call that must never reach a logger.
     */
    private const SECRETS = [
        self::API_KEY,
        'Bearer',
        'Idempotency',
        'idem-LEAK-0001',
        'routable-php',
        'otok_LEAK',
        'tgtok_LEAK',
        'tok_LEAK',
        'whsec_',
        'fp_',
        'https://',
        'http://',
        '@example.com',
        'Jane',
        'Ada Lovelace',
        '+4479',
        '4242424242424242',
        '203.0.113.7',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        $files = glob(__DIR__ . '/Fixtures/*.json');
        self::assertNotFalse($files);
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            $name = basename($file, '.json');

            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testNoFixtureLeaks(string $name): void
    {
        $this->http->queue(new Response(200, ['Request-Id' => 'req_1'], Fixture::raw($name)));

        try {
            $this->logged->payments->retrieve('pay_123');
        } catch (UnexpectedValueException) {
            // The fixture isn't a payment: only the log matters here.
        }

        $fixture = Fixture::json($name);
        $logged = $this->logger->last()->body;
        self::assertIsArray($logged);
        self::assertSameSize($fixture, $logged);
        self::assertClean($fixture, $logged, $name);

        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $this->logger->text(), $name);
        }
        self::assertStringNotContainsString('tok_', $this->logger->text(), $name);
    }

    public function testTheWebhookFixtureDoesNotLeak(): void
    {
        $body = LogSanitizer::json(Fixture::raw('webhook/payment_succeeded'));

        self::assertIsArray($body);
        self::assertSame('evt_0123456789abcdefABCD', $body['id']);
        self::assertSame('payment.succeeded', $body['type']);
        self::assertSame(['object' => ['id' => 'pay_0123456789abcdefABCD', 'object' => 'payment', 'amount' => 500, 'currency' => 'USD', 'status' => 'succeeded', 'livemode' => false]], $body['data']);
    }

    /**
     * Each way out of a call, with everything forbidden in the input.
     *
     * @return iterable<string, array{\Closure(FakeHttpClient): mixed}>
     */
    public static function outcomes(): iterable
    {
        yield 'success' => [static fn(FakeHttpClient $h) => $h->queueJson(201, self::dirtyAnswer())];
        yield 'API error' => [static fn(FakeHttpClient $h) => $h->queueJson(400, ['error' => self::dirtyAnswer() + ['type' => 'invalid_request_error', 'code' => 'invalid_amount']])];
        yield 'retried, then success' => [static fn(FakeHttpClient $h) => $h->queueError(500, 'api_error', 'internal_error')->queueTransportError('LEAK https://api.example.com?email=jane@example.com')->queueJson(201, self::dirtyAnswer())];
        yield 'transport failure' => [static fn(FakeHttpClient $h) => $h->queueTransportError('https://api.example.com?email=jane@example.com ' . self::API_KEY)->queueTransportError('x')->queueTransportError('y')];
        yield 'a proxy page' => [static fn(FakeHttpClient $h) => $h->queue(new Response(400, ['Set-Cookie' => 'Jane'], '<html>Jane jane@example.com ' . self::API_KEY . '</html>'))];
    }

    /**
     * @return array<string, mixed>
     */
    private static function dirtyAnswer(): array
    {
        return [
            'id' => 'pay_1',
            'status' => 'requires_action',
            'client_secret' => 'tok_LEAK',
            'card_token' => 'otok_LEAK',
            'token' => 'tgtok_LEAK',
            'checkout' => ['url' => 'https://pay.example.com/c/LEAK', 'ticket' => 'LEAK'],
            'next_action' => ['type' => 'three_d_secure', 'url' => 'https://acs.example.com/LEAK'],
            'customer_details' => ['email' => 'jane@example.com', 'name' => 'Jane', 'phone' => '+447911123456', 'ip' => '203.0.113.7'],
            'number' => '4242424242424242',
            'cvc' => '123',
            'secret' => 'whsec_LEAK',
            'message' => 'Jane jane@example.com',
        ];
    }

    /**
     * @param \Closure(FakeHttpClient): mixed $queue
     */
    #[DataProvider('outcomes')]
    public function testNothingForbiddenIsLoggedWhateverTheOutcome(\Closure $queue): void
    {
        $queue($this->http);

        try {
            $this->logged->payments->create([
                'amount' => 4999,
                'currency' => 'EUR',
                'card_token' => 'otok_LEAK',
                'return_url' => 'https://shop.example.com/return',
                'customer' => ['email' => 'jane@example.com', 'name' => 'Jane Doe', 'phone' => '+447911123456', 'metadata' => ['ip' => '203.0.113.7']],
                'metadata' => ['note' => 'Jane'],
                'description' => 'Jane',
            ], 'idem-LEAK-0001');
        } catch (RoutableException) {
        }

        self::assertNotSame([], $this->logger->events);
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $this->logger->text());
        }
        self::assertStringNotContainsString('LEAK', $this->logger->text());
    }

    // ── A logger can't change a result ───────────────────────────────────────

    /**
     * @return iterable<string, array{\Throwable, LogEventType|null}>
     */
    public static function throwingLoggers(): iterable
    {
        foreach (['exception' => new \RuntimeException('boom'), 'error' => new \TypeError('boom'), 'SDK exception' => new TransportException('boom')] as $name => $throwable) {
            yield $name . ' always' => [$throwable, null];
            yield $name . ' on requests' => [$throwable, LogEventType::Request];
            yield $name . ' on responses' => [$throwable, LogEventType::Response];
            yield $name . ' on errors' => [$throwable, LogEventType::Error];
        }
    }

    private static function throwingLogger(\Throwable $throwable, ?LogEventType $on): Logger
    {
        return new class ($throwable, $on) implements Logger {
            public function __construct(private readonly \Throwable $throwable, private readonly ?LogEventType $on) {}

            public function log(LogEvent $event): void
            {
                if ($this->on === null || $this->on === $event->type) {
                    throw $this->throwable;
                }
            }
        };
    }

    #[DataProvider('throwingLoggers')]
    public function testAThrowingLoggerDoesNotBreakASuccessOrItsRetries(\Throwable $throwable, ?LogEventType $on): void
    {
        $this->http->queueError(500, 'api_error', 'internal_error');
        $this->http->queueTransportError();
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $payment = $this->client(['logger' => self::throwingLogger($throwable, $on)])->payments->create(['amount' => 4999, 'currency' => 'EUR']);

        self::assertSame(Fixture::json('payment_created')['id'], $payment->id);
        self::assertCount(3, $this->http->requests);
        self::assertCount(2, $this->sleeper->sleeps);
    }

    #[DataProvider('throwingLoggers')]
    public function testAThrowingLoggerDoesNotChangeTheFailure(\Throwable $throwable, ?LogEventType $on): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        try {
            $this->client(['logger' => self::throwingLogger($throwable, $on)])->payments->retrieve('pay_123');
            self::fail('Expected a NotFoundException.');
        } catch (NotFoundException $e) {
            self::assertSame('resource_missing', $e->errorCode);
        }
        self::assertCount(1, $this->http->requests);
    }

    #[DataProvider('throwingLoggers')]
    public function testAThrowingLoggerDoesNotChangeATransportFailure(\Throwable $throwable, ?LogEventType $on): void
    {
        $this->http->queueTransportError('the real one');

        try {
            $this->client(['logger' => self::throwingLogger($throwable, $on), 'max_retries' => 0])->payments->retrieve('pay_123');
            self::fail('Expected a TransportException.');
        } catch (TransportException $e) {
            self::assertSame('the real one', $e->getMessage());
        }
    }

    public function testTheDebugOutputOfAnEventHasNoSecrets(): void
    {
        $this->http->queueJson(201, Fixture::json('payment_created'));

        $this->logged->payments->create(['amount' => 4999, 'currency' => 'EUR', 'card_token' => 'otok_LEAK']);

        self::assertStringNotContainsString('otok_LEAK', print_r($this->logger->events, true));
    }

    public function testToArrayNamesEveryField(): void
    {
        $this->http->queueError(422, 'invalid_request_error', 'invalid_amount', 'amount');

        try {
            $this->logged->payments->retrieve('pay_123');
            self::fail('Expected an exception.');
        } catch (InvalidRequestException) {
        }

        $line = $this->logger->last()->toArray();
        self::assertIsInt($line['duration_ms']);
        unset($line['duration_ms'], $line['body']);
        self::assertSame(
            [
                'type' => 'error',
                'method' => 'GET',
                'path' => '/v1/payments/pay_123',
                'attempt' => 1,
                'status' => 422,
                'request_id' => 'req_err0000000000000000000000',
                'error_type' => 'invalid_request_error',
                'error_code' => 'invalid_amount',
                'will_retry' => false,
            ],
            $line,
        );
    }

    /**
     * The fields of `$logged` are the allowlisted part of `$input`, the rest `[removed]`.
     *
     * @param array<array-key, mixed> $input
     * @param array<array-key, mixed> $logged
     */
    private static function assertClean(array $input, array $logged, string $where): void
    {
        foreach ($input as $key => $value) {
            $at = $where . '.' . $key;
            self::assertArrayHasKey($key, $logged, $at);
            if (!\is_string($key)) {
                self::assertTrue(\is_array($value) ? \is_array($logged[$key]) : $logged[$key] === '[removed]', $at);
            } elseif (!\in_array($key, LogSanitizer::ALLOWED_FIELDS, true)) {
                self::assertSame('[removed]', $logged[$key], $at);

                continue;
            }
            if (\is_array($value)) {
                self::assertIsArray($logged[$key], $at);
                self::assertClean($value, $logged[$key], $at);
            }
        }
    }
}

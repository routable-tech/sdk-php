<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Exception\InvalidArgumentException;
use Routable\Internal\Requester;
use Routable\RoutableClient;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\FakeHttpClient;
use Routable\Tests\Support\FakeSleeper;
use Routable\Tests\Support\Fixture;

/**
 * The SDK always identifies itself as exactly `routable-php/<SDK version> PHP/<PHP version>`, and nothing a caller
 * passes (options, params, headers) can change it.
 */
final class UserAgentTest extends ApiTestCase
{
    private const FORMAT = '#^routable-php/(\d+\.\d+\.\d+) PHP/(\S+)$#';

    public function testTheVersionIsSemver(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', RoutableClient::VERSION);
    }

    public function testTheVersionIsTheLatestReleaseInTheChangelog(): void
    {
        $changelog = (string) file_get_contents(\dirname(__DIR__) . '/CHANGELOG.md');
        if (preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $m) !== 1) {
            self::fail('The changelog has no release.');
        }
        self::assertSame($m[1], RoutableClient::VERSION);
    }

    public function testTheUserAgentIsBuiltInternally(): void
    {
        self::assertSame(\sprintf('routable-php/%s PHP/%s', RoutableClient::VERSION, \PHP_VERSION), Requester::userAgent());

        $params = array_map(
            static fn(\ReflectionParameter $p): string => strtolower($p->getName()),
            (new \ReflectionMethod(Requester::class, '__construct'))->getParameters(),
        );
        foreach ($params as $name) {
            self::assertStringNotContainsString('agent', $name, 'the requester takes no user agent');
            self::assertStringNotContainsString('header', $name, 'the requester takes no default headers');
        }
    }

    /**
     * @return iterable<string, array{\Closure(RoutableClient): mixed, int, array<string, mixed>|string}>
     */
    public static function calls(): iterable
    {
        $payment = Fixture::json('payment_minimal');
        yield 'GET' => [static fn(RoutableClient $r) => $r->payments->retrieve('pay_123'), 200, $payment];
        yield 'GET list' => [static fn(RoutableClient $r) => $r->payments->list(['limit' => 1]), 200, Fixture::page([$payment], false)];
        yield 'POST' => [
            static fn(RoutableClient $r) => $r->payments->create(['amount' => 100, 'currency' => 'EUR', 'return_url' => 'https://shop.example/r']),
            201,
            $payment,
        ];
        yield 'POST with header-like params' => [
            static fn(RoutableClient $r) => $r->payments->create([
                'amount' => 100,
                'currency' => 'EUR',
                'return_url' => 'https://shop.example/r',
                'description' => "x\r\nUser-Agent: evil/1.0",
                'metadata' => ['User-Agent' => 'evil/1.0'],
            ], 'key-user-agent-evil'),
            201,
            $payment,
        ];
        yield 'PATCH' => [static fn(RoutableClient $r) => $r->customers->update('cus_123', ['name' => 'Ada']), 200, Fixture::json('customer_full')];
        yield 'DELETE' => [static fn(RoutableClient $r) => $r->cards->delete('tok_123'), 204, ''];
    }

    /**
     * @param \Closure(RoutableClient): mixed $call
     * @param array<string, mixed>|string     $body
     */
    #[DataProvider('calls')]
    public function testEveryRequestCarriesExactlyTheSdkUserAgent(\Closure $call, int $status, array|string $body): void
    {
        $this->http->queueJson($status, $body);

        $call($this->routable);

        self::assertCount(1, $this->http->requests);
        self::assertUserAgent($this->http->lastRequest()->header('User-Agent'));
    }

    public function testRetriesKeepTheUserAgent(): void
    {
        $this->http->queueJson(500, ['error' => ['type' => 'api_error', 'code' => 'internal', 'message' => 'x', 'request_id' => 'req_1']]);
        $this->http->queueJson(503, ['error' => ['type' => 'api_error', 'code' => 'internal', 'message' => 'x', 'request_id' => 'req_2']]);
        $this->http->queueJson(200, Fixture::json('payment_minimal'));

        $this->routable->payments->retrieve('pay_123');

        self::assertCount(3, $this->http->requests);
        foreach ($this->http->requests as $request) {
            self::assertUserAgent($request->header('User-Agent'));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function allowedOptions(): iterable
    {
        yield 'none' => [[]];
        yield 'base_url' => [['base_url' => 'http://localhost:8080/v1']];
        yield 'retries and timeouts' => [['max_retries' => 0, 'timeout' => 5, 'connect_timeout' => 1]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('allowedOptions')]
    public function testNoOptionChangesTheUserAgent(array $options): void
    {
        $http = new FakeHttpClient();
        $http->queueJson(200, Fixture::json('payment_minimal'));
        /** @phpstan-ignore argument.type (options from a provider) */
        $client = new RoutableClient(self::API_KEY, $options + ['base_url' => 'https://api.example.com/v1', 'http_client' => $http, 'sleeper' => new FakeSleeper()]);

        $client->payments->retrieve('pay_123');

        self::assertUserAgent($http->lastRequest()->header('User-Agent'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedOptions(): iterable
    {
        foreach (['app_info', 'user_agent', 'userAgent', 'User-Agent', 'headers', 'default_headers'] as $option) {
            yield $option => [$option];
        }
    }

    #[DataProvider('refusedOptions')]
    public function testOptionsThatCouldSetTheUserAgentAreRefused(string $option): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown option(s): ' . $option);

        /** @phpstan-ignore argument.type (an unknown option on purpose) */
        new RoutableClient(self::API_KEY, [$option => 'evil/1.0']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedHeaders(): iterable
    {
        foreach (['User-Agent', 'user-agent', 'USER-AGENT', 'Authorization', 'authorization', 'Accept', 'Content-Type', 'Idempotency-Key'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('protectedHeaders')]
    public function testExtraHeadersCannotOverrideTheSdksOwn(string $name): void
    {
        $requester = new Requester(self::API_KEY, self::BASE_URL, $this->http, 0, $this->sleeper);

        try {
            $requester->request('GET', '/payments/pay_123', headers: [$name => 'evil/1.0']);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($name, $e->getMessage());
        }
        self::assertSame([], $this->http->requests, 'nothing was sent');
    }

    private static function assertUserAgent(?string $userAgent): void
    {
        self::assertNotNull($userAgent);
        if (preg_match(self::FORMAT, $userAgent, $m) !== 1) {
            self::fail("User-Agent `{$userAgent}` isn't the SDK's format.");
        }
        self::assertSame(RoutableClient::VERSION, $m[1]);
        self::assertSame(\PHP_VERSION, $m[2]);
    }
}

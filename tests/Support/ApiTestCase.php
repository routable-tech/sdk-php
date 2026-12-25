<?php

declare(strict_types=1);

namespace Routable\Tests\Support;

use PHPUnit\Framework\TestCase;
use Routable\RoutableClient;

/**
 * Base for tests that call the API through a {@see RoutableClient} on a {@see FakeHttpClient}.
 *
 * `$this->routable` uses a sandbox key, the fake client and a {@see FakeSleeper}, so retries never wait.
 */
abstract class ApiTestCase extends TestCase
{
    public const API_KEY = 'sk_test_51FakeKeyForTheSdkTests00000000';

    public const BASE_URL = 'https://api.example.com/v1';

    protected FakeHttpClient $http;

    protected FakeSleeper $sleeper;

    protected RoutableClient $routable;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->sleeper = new FakeSleeper();
        $this->routable = $this->client();
    }

    /**
     * A client on this test's fake HTTP client and sleeper, at {@see self::BASE_URL} unless told otherwise.
     *
     * @param array<string, mixed> $options Extra options (`max_retries`, `timeout`, …).
     */
    protected function client(array $options = [], string $apiKey = self::API_KEY): RoutableClient
    {
        /** @phpstan-ignore argument.type (options are checked at runtime; tests pass bad ones on purpose) */
        return new RoutableClient($apiKey, ['http_client' => $this->http, 'sleeper' => $this->sleeper] + $options + ['base_url' => self::BASE_URL]);
    }

    /**
     * Path and query of a request URL, without the base URL.
     */
    protected static function pathOf(string $url): string
    {
        return substr($url, \strlen(self::BASE_URL));
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\TransportException;
use Routable\Http\CurlHttpClient;
use Routable\Http\Request;

/**
 * No server is started: these cover what can be checked without one.
 */
final class CurlHttpClientTest extends TestCase
{
    public function testConnectionFailureIsATransportException(): void
    {
        // Port 1 on loopback refuses connections at once.
        $client = new CurlHttpClient(5, 1);

        try {
            $client->send(new Request('GET', 'http://127.0.0.1:1/v1/payments?limit=1', ['Authorization' => 'Bearer sk_test_secret']));
            self::fail('Expected a TransportException.');
        } catch (TransportException $e) {
            self::assertStringContainsString('Could not reach the Routable API (GET http://127.0.0.1:1/v1/payments)', $e->getMessage());
            self::assertStringNotContainsString('limit=1', $e->getMessage(), 'no query string in the message');
            self::assertStringNotContainsString('sk_test_secret', $e->getMessage());
            self::assertGreaterThan(0, $e->getCode(), 'the curl error number');
        }
    }

    public function testTheClientIsUsableAfterAFailure(): void
    {
        $client = new CurlHttpClient(5, 1);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $client->send(new Request('POST', 'http://127.0.0.1:1/v1/payments', [], '{}'));
                self::fail('Expected a TransportException.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOnlyHttpSchemesAreSpoken(): void
    {
        $this->expectException(TransportException::class);

        (new CurlHttpClient())->send(new Request('GET', 'file:///etc/passwd'));
    }

    /**
     * @return iterable<string, array{float, float}>
     */
    public static function invalidTimeouts(): iterable
    {
        yield 'zero timeout' => [0.0, 10.0];
        yield 'negative connect timeout' => [60.0, -1.0];
    }

    #[DataProvider('invalidTimeouts')]
    public function testInvalidTimeoutsAreRefused(float $timeout, float $connectTimeout): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CurlHttpClient($timeout, $connectTimeout);
    }

    public function testEmptyUrlIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CurlHttpClient())->send(new Request('GET', ''));
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Routable\Exception\TransportException;
use Routable\Http\Psr18HttpClient;
use Routable\Http\Request;
use Routable\RoutableClient;
use Routable\Tests\Support\Fixture;

final class Psr18HttpClientTest extends TestCase
{
    public function testSendsTheRequestAndReadsTheResponse(): void
    {
        $psr = new RecordingPsr18Client(new PsrResponse(
            422,
            ['Content-Type' => 'application/json', 'Set-Cookie' => ['a=1', 'b=2'], 'Request-Id' => 'req_1'],
            '{"error":{}}',
        ));
        $factory = new Psr17Factory();

        $response = (new Psr18HttpClient($psr, $factory, $factory))->send(new Request(
            'POST',
            'https://api.example.com/v1/payments?x=1',
            ['Authorization' => 'Bearer sk_test_x', 'Idempotency-Key' => 'key-12345'],
            '{"amount":1}',
        ));

        $sent = $psr->request;
        self::assertNotNull($sent);
        self::assertSame('POST', $sent->getMethod());
        self::assertSame('https://api.example.com/v1/payments?x=1', (string) $sent->getUri());
        self::assertSame('Bearer sk_test_x', $sent->getHeaderLine('Authorization'));
        self::assertSame('key-12345', $sent->getHeaderLine('Idempotency-Key'));
        self::assertSame('{"amount":1}', (string) $sent->getBody());

        self::assertSame(422, $response->status, 'error statuses are returned, not thrown');
        self::assertSame('{"error":{}}', $response->body);
        self::assertSame('req_1', $response->header('request-id'));
        self::assertSame('a=1, b=2', $response->header('Set-Cookie'));
    }

    public function testNoBodyIsSentForNull(): void
    {
        $psr = new RecordingPsr18Client(new PsrResponse(200));
        $factory = new Psr17Factory();

        (new Psr18HttpClient($psr, $factory, $factory))->send(new Request('GET', 'https://api.example.com/v1/payments'));

        self::assertSame('', (string) $psr->request?->getBody());
    }

    public function testClientExceptionsAreTransportExceptions(): void
    {
        $failure = new class ('connection refused') extends \RuntimeException implements ClientExceptionInterface {};
        $psr = new RecordingPsr18Client($failure);
        $factory = new Psr17Factory();

        try {
            (new Psr18HttpClient($psr, $factory, $factory))->send(new Request('GET', 'https://api.example.com/v1/payments'));
            self::fail('Expected a TransportException.');
        } catch (TransportException $e) {
            self::assertSame('Could not reach the Routable API: connection refused', $e->getMessage());
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testWorksAsTheSdksHttpClient(): void
    {
        $psr = new RecordingPsr18Client(new PsrResponse(200, [], Fixture::raw('payment_minimal')));
        $factory = new Psr17Factory();
        $routable = new RoutableClient('sk_test_abc12345', ['base_url' => 'https://api.example.com/v1', 'http_client' => new Psr18HttpClient($psr, $factory, $factory)]);

        $payment = $routable->payments->retrieve('pay_Min1mal000000000');

        self::assertSame('pay_Min1mal000000000', $payment->id);
        self::assertSame('https://api.example.com/v1/payments/pay_Min1mal000000000', (string) $psr->request?->getUri());
    }
}

/**
 * A PSR-18 client answering one fixed response (or throwing), recording the request.
 */
final class RecordingPsr18Client implements ClientInterface
{
    public ?RequestInterface $request = null;

    public function __construct(private readonly ResponseInterface|ClientExceptionInterface $answer) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->request = $request;
        if ($this->answer instanceof ClientExceptionInterface) {
            throw $this->answer;
        }

        return $this->answer;
    }
}

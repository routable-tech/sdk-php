<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\WebhookDeliveryStatus;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\InvalidRequestException;
use Routable\Internal\Requester;
use Routable\RoutableClient;
use Routable\Service\WebhookDeliveryService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class WebhookDeliveryServiceTest extends ApiTestCase
{
    private WebhookDeliveryService $deliveries;

    protected function setUp(): void
    {
        parent::setUp();
        // Built as RoutableClient builds it, on the fake HTTP client and sleeper.
        $this->deliveries = new WebhookDeliveryService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testRetrieveWithAttempts(): void
    {
        $this->http->queueJson(200, Fixture::json('webhook_delivery_with_attempts'));

        $delivery = $this->deliveries->retrieve('whd_5Gh2jK8lM3nP6qRs');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/webhook-deliveries/whd_5Gh2jK8lM3nP6qRs', self::pathOf($request->url));
        self::assertSame('whd_5Gh2jK8lM3nP6qRs', $delivery->id);
        self::assertCount(2, $delivery->attemptList);
    }

    public function testResend(): void
    {
        $this->http->queueJson(202, Fixture::with('webhook_delivery', ['status' => 'pending', 'attempts' => 3]));

        $delivery = $this->deliveries->resend('whd_5Gh2jK8lM3nP6qRs', 'resend-whd-1');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/webhook-deliveries/whd_5Gh2jK8lM3nP6qRs/resend', self::pathOf($request->url));
        self::assertSame('resend-whd-1', $request->header('Idempotency-Key'));
        self::assertNull($request->body);
        self::assertSame(WebhookDeliveryStatus::Pending, $delivery->status);
        self::assertSame(3, $delivery->attempts);
    }

    public function testResendMakesAnIdempotencyKeyWhenNoneIsGiven(): void
    {
        $this->http->queueJson(202, Fixture::json('webhook_delivery'));

        $this->deliveries->resend('whd_5Gh2jK8lM3nP6qRs');

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function resendRefusals(): iterable
    {
        yield 'test webhook' => ['test_delivery'];
        yield 'endpoint gone' => ['endpoint_deleted'];
    }

    #[DataProvider('resendRefusals')]
    public function testResendRefused(string $code): void
    {
        $this->http->queueError(422, 'invalid_request_error', $code);

        try {
            $this->deliveries->resend('whd_5Gh2jK8lM3nP6qRs');
            self::fail('Expected an InvalidRequestException.');
        } catch (InvalidRequestException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('webhook_delivery'));
        $this->http->queueJson(202, Fixture::json('webhook_delivery'));

        $this->deliveries->retrieve('whd_1/../x?y#z');
        $this->deliveries->resend('whd 1');

        self::assertSame('/webhook-deliveries/whd_1%2F..%2Fx%3Fy%23z', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/webhook-deliveries/whd%201/resend', self::pathOf($this->http->requests[1]->url));
    }

    /**
     * @return iterable<string, array{\Closure(WebhookDeliveryService): mixed}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(WebhookDeliveryService $s) => $s->retrieve('')];
        yield 'resend' => [static fn(WebhookDeliveryService $s) => $s->resend(' ')];
    }

    /**
     * @param \Closure(WebhookDeliveryService): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->deliveries);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`id` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\WebhookDeliveryError;
use Routable\Enum\WebhookDeliveryStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\WebhookDelivery;
use Routable\Tests\Support\Fixture;

final class WebhookDeliveryTest extends TestCase
{
    public function testDeliveryFromAList(): void
    {
        $data = Fixture::json('webhook_delivery');
        $delivery = WebhookDelivery::fromArray($data);

        self::assertSame('whd_5Gh2jK8lM3nP6qRs', $delivery->id);
        self::assertSame('we_8Kd3mP7qR2sT5vXy', $delivery->endpoint);
        self::assertSame('https://shop.example.com/webhooks/routable', $delivery->endpointUrl);
        self::assertSame('evt_0123456789abcdefABCD', $delivery->event);
        self::assertSame('payment.succeeded', $delivery->eventType);
        self::assertFalse($delivery->test);
        self::assertSame(WebhookDeliveryStatus::Retrying, $delivery->status);
        self::assertSame(2, $delivery->attempts);
        self::assertSame('2026-10-11T09:05:00+00:00', $delivery->nextAttemptAt?->format(\DATE_ATOM));
        self::assertSame('2026-10-11T08:35:00+00:00', $delivery->lastAttemptAt?->format(\DATE_ATOM));
        self::assertSame('2026-10-11T08:30:00+00:00', $delivery->createdAt->format(\DATE_ATOM));
        self::assertFalse($delivery->livemode);
        self::assertSame([], $delivery->attemptList, 'tries come only on retrieve');
        self::assertSame($data, $delivery->raw);
    }

    public function testDeliveryWithItsAttempts(): void
    {
        $delivery = WebhookDelivery::fromArray(Fixture::json('webhook_delivery_with_attempts'));

        self::assertCount(2, $delivery->attemptList);
        [$first, $second] = $delivery->attemptList;

        self::assertSame(1, $first->number);
        self::assertFalse($first->manual);
        self::assertSame('https://shop.example.com/webhooks/routable', $first->url);
        self::assertSame('evt_0123456789abcdefABCD', $first->request->headers['Webhook-Id']);
        self::assertSame('{"id":"evt_0123456789abcdefABCD","object":"event"}', $first->request->body);
        self::assertSame(500, $first->response?->status);
        self::assertSame('Internal Server Error', $first->response->body);
        self::assertFalse($first->response->truncated);
        self::assertNull($first->error);
        self::assertSame(412, $first->durationMs);
        self::assertSame('2026-10-11T08:30:01+00:00', $first->attemptedAt->format(\DATE_ATOM));

        self::assertSame(2, $second->number);
        self::assertTrue($second->manual);
        self::assertSame([], $second->request->headers);
        self::assertNull($second->response);
        self::assertSame(WebhookDeliveryError::Timeout, $second->error);
        self::assertSame(10000, $second->durationMs);
    }

    public function testPendingDeliveryHasNoAttemptTimes(): void
    {
        $delivery = WebhookDelivery::fromArray(Fixture::with('webhook_delivery', [
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => null,
            'last_attempt_at' => null,
            'test' => true,
        ]));

        self::assertSame(WebhookDeliveryStatus::Pending, $delivery->status);
        self::assertSame(0, $delivery->attempts);
        self::assertNull($delivery->nextAttemptAt);
        self::assertNull($delivery->lastAttemptAt);
        self::assertTrue($delivery->test);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(WebhookDelivery): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        yield 'status' => [Fixture::with('webhook_delivery', ['status' => 'paused']), static fn(WebhookDelivery $d) => $d->status];
        yield 'attempt error' => [
            Fixture::set(Fixture::json('webhook_delivery_with_attempts'), 'attempt_list.1.error', 'http2'),
            static fn(WebhookDelivery $d) => $d->attemptList[1]->error,
        ];
    }

    /**
     * @param array<string, mixed>              $data
     * @param \Closure(WebhookDelivery): mixed  $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $data, \Closure $read): void
    {
        $value = $read(WebhookDelivery::fromArray($data));

        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
    }

    public function testUnknownEventTypeIsKeptAsSent(): void
    {
        $delivery = WebhookDelivery::fromArray(Fixture::with('webhook_delivery', ['event_type' => 'dispute.created']));

        self::assertSame('dispute.created', $delivery->eventType);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidDeliveries(): iterable
    {
        foreach (['id', 'endpoint', 'endpoint_url', 'event', 'event_type', 'test', 'status', 'attempts', 'created_at', 'livemode'] as $required) {
            yield 'missing ' . $required => [Fixture::with('webhook_delivery', [], [$required]), $required, 'is missing'];
        }
        $full = Fixture::json('webhook_delivery_with_attempts');

        yield 'string attempts' => [Fixture::with('webhook_delivery', ['attempts' => '2']), 'attempts', 'must be an integer, got string'];
        yield 'bad next_attempt_at' => [Fixture::with('webhook_delivery', ['next_attempt_at' => 'soon']), 'next_attempt_at', 'must be an RFC 3339 date-time, got "soon"'];
        yield 'attempt_list an object' => [Fixture::set($full, 'attempt_list', ['a' => 1]), 'attempt_list', 'must be a list, got object'];
        $list = $full['attempt_list'];
        \assert(\is_array($list) && \is_array($list[0]));
        foreach (['number', 'manual', 'url', 'request', 'duration_ms', 'attempted_at'] as $required) {
            $attempt = $list[0];
            unset($attempt[$required]);
            yield 'attempt missing ' . $required => [Fixture::set($full, 'attempt_list.0', $attempt), 'attempt_list[0].' . $required, 'is missing'];
        }
        yield 'attempt request without body' => [Fixture::set($full, 'attempt_list.0.request', ['headers' => []]), 'attempt_list[0].request.body', 'is missing'];
        yield 'attempt header not a string' => [Fixture::set($full, 'attempt_list.0.request.headers', ['X-Count' => 3]), 'attempt_list[0].request.headers.X-Count', 'must be a string, got int'];
        yield 'attempt response without status' => [Fixture::set($full, 'attempt_list.0.response', ['body' => '', 'truncated' => false]), 'attempt_list[0].response.status', 'is missing'];
        yield 'attempt response truncated a string' => [Fixture::set($full, 'attempt_list.0.response.truncated', 'no'), 'attempt_list[0].response.truncated', 'must be a boolean, got string'];
        yield 'attempt error an int' => [Fixture::set($full, 'attempt_list.1.error', 5), 'attempt_list[1].error', 'must be a string, got int'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidDeliveries')]
    public function testInvalidDeliveryNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            WebhookDelivery::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }
}

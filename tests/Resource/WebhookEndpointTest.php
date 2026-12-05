<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\WebhookEndpointStatus;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\WebhookEndpoint;
use Routable\Tests\Support\Fixture;

final class WebhookEndpointTest extends TestCase
{
    private const SECRET = 'whsec_SuperSecretSigningKey0123456789';

    public function testCreatedEndpointWithItsSecret(): void
    {
        $data = Fixture::json('webhook_endpoint_created');
        $endpoint = WebhookEndpoint::fromArray($data);

        self::assertSame('we_8Kd3mP7qR2sT5vXy', $endpoint->id);
        self::assertSame('https://shop.example.com/webhooks/routable', $endpoint->url);
        self::assertSame(['payment.succeeded', 'payment.failed', 'refund.succeeded'], $endpoint->enabledEvents);
        self::assertSame(WebhookEndpointStatus::Enabled, $endpoint->status);
        self::assertSame('Order fulfilment', $endpoint->description);
        self::assertSame(self::SECRET, $endpoint->secret);
        self::assertSame('2026-10-11T08:00:00+00:00', $endpoint->createdAt->format(\DATE_ATOM));
        self::assertFalse($endpoint->livemode);
        self::assertNull($endpoint->failingSince);
        self::assertSame($data, $endpoint->raw);
    }

    public function testRetrievedEndpointHasNoSecret(): void
    {
        $endpoint = WebhookEndpoint::fromArray(Fixture::json('webhook_endpoint'));

        self::assertSame(['*'], $endpoint->enabledEvents);
        self::assertSame(WebhookEndpointStatus::Disabled, $endpoint->status);
        self::assertSame('', $endpoint->description);
        self::assertNull($endpoint->secret);
        self::assertTrue($endpoint->livemode);
        self::assertSame('2026-10-01T09:30:00.123456+00:00', $endpoint->createdAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2026-10-08T00:15:00+00:00', $endpoint->failingSince?->format(\DATE_ATOM));
    }

    public function testUnknownStatusReadsAsUnknown(): void
    {
        $data = Fixture::with('webhook_endpoint', ['status' => 'paused']);
        $endpoint = WebhookEndpoint::fromArray($data);

        self::assertSame(WebhookEndpointStatus::Unknown, $endpoint->status);
        self::assertSame('paused', $endpoint->raw['status']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidEndpoints(): iterable
    {
        foreach (['id', 'url', 'enabled_events', 'status', 'description', 'created_at', 'livemode'] as $required) {
            yield 'missing ' . $required => [Fixture::with('webhook_endpoint', [], [$required]), $required, 'is missing'];
        }
        yield 'int id' => [Fixture::with('webhook_endpoint', ['id' => 7]), 'id', 'must be a string, got int'];
        yield 'enabled_events an object' => [Fixture::with('webhook_endpoint', ['enabled_events' => ['a' => 'b']]), 'enabled_events', 'must be a list, got object'];
        yield 'enabled_events entry not a string' => [Fixture::with('webhook_endpoint', ['enabled_events' => ['*', 3]]), 'enabled_events[1]', 'must be a string, got int'];
        yield 'secret not a string' => [Fixture::with('webhook_endpoint', ['secret' => true]), 'secret', 'must be a string, got bool'];
        yield 'bad failing_since' => [Fixture::with('webhook_endpoint', ['failing_since' => 'last week']), 'failing_since', 'must be an RFC 3339 date-time, got "last week"'];
        yield 'string livemode' => [Fixture::with('webhook_endpoint', ['livemode' => 'true']), 'livemode', 'must be a boolean, got string'];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidEndpoints')]
    public function testInvalidEndpointNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            WebhookEndpoint::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
        }
    }

    public function testDebugOutputRedactsTheSecret(): void
    {
        $endpoint = WebhookEndpoint::fromArray(Fixture::json('webhook_endpoint_created'));

        foreach ([self::dump($endpoint), print_r($endpoint, true)] as $output) {
            self::assertStringNotContainsString(self::SECRET, $output);
            self::assertStringNotContainsString('SuperSecret', $output);
            self::assertStringContainsString('[redacted]', $output);
            self::assertStringContainsString('we_8Kd3mP7qR2sT5vXy', $output);
        }

        // The real value stays readable in code.
        self::assertSame(self::SECRET, $endpoint->secret);
        self::assertSame(self::SECRET, $endpoint->raw['secret']);
    }

    public function testDebugOutputWithoutASecretKeepsTheNull(): void
    {
        $info = WebhookEndpoint::fromArray(Fixture::json('webhook_endpoint'))->__debugInfo();

        self::assertNull($info['secret']);
        self::assertSame('we_2Lm9nQ4rS7tV1wXz', $info['id']);
        self::assertIsArray($info['raw']);
        self::assertArrayNotHasKey('secret', $info['raw']);
    }

    private static function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }
}

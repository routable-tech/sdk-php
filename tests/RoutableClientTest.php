<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\RoutableException;
use Routable\RoutableClient;
use Routable\Service\AccountService;
use Routable\Service\CardService;
use Routable\Service\CheckoutBrandService;
use Routable\Service\CustomerService;
use Routable\Service\DisputeService;
use Routable\Service\EventService;
use Routable\Service\PaymentLinkService;
use Routable\Service\PaymentService;
use Routable\Service\RefundService;
use Routable\Service\RoutingProfileService;
use Routable\Service\WebhookDeliveryService;
use Routable\Service\WebhookEndpointService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class RoutableClientTest extends ApiTestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function baseUrls(): iterable
    {
        yield 'sandbox key' => ['sk_test_abc12345', ['base_url' => 'https://api.sandbox.example/v1'], 'https://api.sandbox.example/v1'];
        yield 'production key' => ['sk_live_abc12345', ['base_url' => 'https://api.example.com/v1'], 'https://api.example.com/v1'];
        yield 'a trailing slash' => ['sk_test_abc12345', ['base_url' => 'http://localhost:8080/v1/'], 'http://localhost:8080/v1'];
        yield 'another key prefix' => ['rk_other_abc', ['base_url' => 'https://gateway.internal/v1'], 'https://gateway.internal/v1'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('baseUrls')]
    public function testRequestsGoToTheBaseUrl(string $key, array $options, string $expected): void
    {
        $client = $this->client($options, $key);
        self::assertSame($expected, $client->baseUrl());

        $this->http->queueJson(200, Fixture::json('payment_minimal'));
        $client->payments->retrieve('pay_123');
        self::assertSame($expected . '/payments/pay_123', $this->http->lastRequest()->url);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'no base_url, sandbox key' => ['sk_test_abc', [], '`base_url` is required'];
        yield 'no base_url, production key' => ['sk_live_abc', [], '`base_url` is required'];
        yield 'no base_url, another key prefix' => ['rk_live_abc', ['max_retries' => 1], '`base_url` is required'];
        yield 'null base_url' => ['sk_test_abc', ['base_url' => null], '`base_url` is required'];
        yield 'empty base_url' => ['sk_test_abc', ['base_url' => ''], '`base_url` must be an absolute'];
        yield 'base_url without a scheme' => ['sk_test_abc', ['base_url' => 'api.example.com/v1'], '`base_url` must be an absolute'];
        yield 'empty key' => ['', [], 'secret key is empty'];
        yield 'blank key' => ['   ', [], 'secret key is empty'];
        yield 'unknown option' => ['sk_test_abc', ['retries' => 3], 'Unknown option(s): retries'];
        yield 'relative base_url' => ['sk_test_abc', ['base_url' => '/v1'], '`base_url` must be an absolute'];
        yield 'non-string base_url' => ['sk_test_abc', ['base_url' => 42], '`base_url` must be an absolute'];
        yield 'negative max_retries' => ['sk_test_abc', ['base_url' => self::BASE_URL, 'max_retries' => -1], '`max_retries`'];
        yield 'string max_retries' => ['sk_test_abc', ['base_url' => self::BASE_URL, 'max_retries' => '2'], '`max_retries`'];
        yield 'zero timeout' => ['sk_test_abc', ['base_url' => self::BASE_URL, 'timeout' => 0], '`timeout`'];
        yield 'string connect_timeout' => ['sk_test_abc', ['base_url' => self::BASE_URL, 'connect_timeout' => '5'], '`connect_timeout`'];
        yield 'http_client not an HttpClient' => ['sk_test_abc', ['base_url' => self::BASE_URL, 'http_client' => new \stdClass()], '`http_client` must implement'];
        yield 'app_info is not an option' => ['sk_test_abc', ['app_info' => ['name' => 'woo']], 'Unknown option(s): app_info'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationIsRefused(string $key, array $options, string $message): void
    {
        try {
            /** @phpstan-ignore argument.type (bad options on purpose) */
            new RoutableClient($key, $options);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(RoutableException::class, $e);
            self::assertStringContainsString($message, $e->getMessage());
            if ($key !== '' && trim($key) !== '') {
                self::assertStringNotContainsString($key, $e->getMessage(), 'the key never appears in errors');
                // Nor in the trace's arguments, which error trackers record (SDK-2).
                foreach ($e->getTrace() as $frame) {
                    if (($frame['class'] ?? '') !== RoutableClient::class) {
                        continue; // this test's own frame holds it, as the caller's would
                    }
                    foreach ($frame['args'] ?? [] as $arg) {
                        self::assertNotSame($key, $arg, 'the key is in the trace of ' . ($frame['function'] ?? '?'));
                    }
                }
            }
        }
    }

    public function testTheBaseUrlIsTheOnlyOptionNeeded(): void
    {
        $client = new RoutableClient('sk_live_abc12345', ['base_url' => 'https://api.example.com/v1']);

        self::assertSame('https://api.example.com/v1', $client->baseUrl());
    }

    public function testRequestHeaders(): void
    {
        $this->http->queueJson(200, Fixture::json('payment_minimal'));
        $this->routable->payments->retrieve('pay_123');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('Bearer ' . self::API_KEY, $request->header('Authorization'));
        self::assertSame('application/json', $request->header('Accept'));
        self::assertSame('routable-php/' . RoutableClient::VERSION . ' PHP/' . \PHP_VERSION, $request->header('User-Agent'));
        self::assertNull($request->header('Content-Type'), 'no body, no content type');
        self::assertNull($request->header('Idempotency-Key'), 'GET takes no idempotency key');
        self::assertNull($request->body);
    }

    public function testTheApiKeyNeverAppearsInDebugOutput(): void
    {
        $client = new RoutableClient('sk_live_TopSecretKeyValue0001', ['base_url' => self::BASE_URL, 'http_client' => $this->http]);
        $this->http->queueJson(200, Fixture::json('payment_minimal'));
        $client->payments->retrieve('pay_123');

        foreach ([$client, $client->payments, $this->http->lastRequest()] as $object) {
            foreach ([self::dump($object), print_r($object, true)] as $output) {
                self::assertStringNotContainsString('TopSecretKeyValue', $output);
            }
        }
        self::assertStringContainsString('[redacted]', self::dump($client));
        self::assertStringContainsString('[redacted]', self::dump($this->http->lastRequest()));
    }

    public function testTheApiKeyIsASensitiveParameter(): void
    {
        $parameter = (new \ReflectionMethod(RoutableClient::class, '__construct'))->getParameters()[0];

        self::assertSame('apiKey', $parameter->getName());
        self::assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function services(): iterable
    {
        yield 'payments' => ['payments', PaymentService::class];
        yield 'refunds' => ['refunds', RefundService::class];
        yield 'disputes' => ['disputes', DisputeService::class];
        yield 'paymentLinks' => ['paymentLinks', PaymentLinkService::class];
        yield 'customers' => ['customers', CustomerService::class];
        yield 'cards' => ['cards', CardService::class];
        yield 'routingProfiles' => ['routingProfiles', RoutingProfileService::class];
        yield 'checkoutBrands' => ['checkoutBrands', CheckoutBrandService::class];
        yield 'webhookEndpoints' => ['webhookEndpoints', WebhookEndpointService::class];
        yield 'webhookDeliveries' => ['webhookDeliveries', WebhookDeliveryService::class];
        yield 'events' => ['events', EventService::class];
        yield 'account' => ['account', AccountService::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('services')]
    public function testServicesAreExposed(string $name, string $class): void
    {
        $property = new \ReflectionProperty(RoutableClient::class, $name);

        self::assertTrue($property->isReadOnly());
        self::assertTrue($property->isPublic());
        self::assertInstanceOf($class, $property->getValue($this->routable), 'set by the constructor');
    }

    private static function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }
}

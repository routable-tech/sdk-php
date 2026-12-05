<?php

declare(strict_types=1);

namespace Routable\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\RoutableClient;

/**
 * Every in-scope API operation has an SDK method.
 *
 * `OPERATIONS` maps each `operationId` of the openapi (tags below; the browser-only Checkout page, including the
 * payment link page, is out of scope) to the client property, service class and method that implement it. An operation whose service isn't built yet is marked incomplete, not failed: build it and the test turns green.
 */
final class CoverageTest extends TestCase
{
    /** The openapi tags the SDK covers. */
    private const TAGS = [
        'Payments',
        'Refunds',
        'Disputes',
        'Payment Links',
        'Customers',
        'Cards',
        'Routing Profiles',
        'Checkout Brands',
        'Webhook Endpoints',
        'Webhook Deliveries',
        'Events',
        'Account',
    ];

    /** @var array<string, array{string, string, string}> operationId → [client property, service class, method] */
    private const OPERATIONS = [
        // Payments
        'createPayment' => ['payments', 'Routable\Service\PaymentService', 'create'],
        'listPayments' => ['payments', 'Routable\Service\PaymentService', 'list'],
        'getPayment' => ['payments', 'Routable\Service\PaymentService', 'retrieve'],
        'capturePayment' => ['payments', 'Routable\Service\PaymentService', 'capture'],
        'cancelPayment' => ['payments', 'Routable\Service\PaymentService', 'cancel'],
        // Refunds
        'createRefund' => ['refunds', 'Routable\Service\RefundService', 'create'],
        'listRefunds' => ['refunds', 'Routable\Service\RefundService', 'list'],
        'getRefund' => ['refunds', 'Routable\Service\RefundService', 'retrieve'],
        // Disputes
        'listDisputes' => ['disputes', 'Routable\Service\DisputeService', 'list'],
        'getDispute' => ['disputes', 'Routable\Service\DisputeService', 'retrieve'],
        // Payment links
        'createPaymentLink' => ['paymentLinks', 'Routable\Service\PaymentLinkService', 'create'],
        'listPaymentLinks' => ['paymentLinks', 'Routable\Service\PaymentLinkService', 'list'],
        'getPaymentLink' => ['paymentLinks', 'Routable\Service\PaymentLinkService', 'retrieve'],
        'listPaymentLinkPayments' => ['paymentLinks', 'Routable\Service\PaymentLinkService', 'listPayments'],
        'deactivatePaymentLink' => ['paymentLinks', 'Routable\Service\PaymentLinkService', 'deactivate'],
        // Customers and their saved cards
        'createCustomer' => ['customers', 'Routable\Service\CustomerService', 'create'],
        'listCustomers' => ['customers', 'Routable\Service\CustomerService', 'list'],
        'getCustomer' => ['customers', 'Routable\Service\CustomerService', 'retrieve'],
        'updateCustomer' => ['customers', 'Routable\Service\CustomerService', 'update'],
        'deleteCustomer' => ['customers', 'Routable\Service\CustomerService', 'delete'],
        'listCustomerCards' => ['customers', 'Routable\Service\CustomerService', 'listCards'],
        'getCustomerCard' => ['customers', 'Routable\Service\CustomerService', 'retrieveCard'],
        'removeCustomerCard' => ['customers', 'Routable\Service\CustomerService', 'removeCard'],
        'unblockCustomerCard' => ['customers', 'Routable\Service\CustomerService', 'unblockCard'],
        // Cards
        'getCard' => ['cards', 'Routable\Service\CardService', 'retrieve'],
        'deleteCard' => ['cards', 'Routable\Service\CardService', 'delete'],
        // Routing profiles
        'listRoutingProfiles' => ['routingProfiles', 'Routable\Service\RoutingProfileService', 'list'],
        'getRoutingProfile' => ['routingProfiles', 'Routable\Service\RoutingProfileService', 'retrieve'],
        // Checkout brands
        'listCheckoutBrands' => ['checkoutBrands', 'Routable\Service\CheckoutBrandService', 'list'],
        'getCheckoutBrand' => ['checkoutBrands', 'Routable\Service\CheckoutBrandService', 'retrieve'],
        'getCheckoutBrandLogo' => ['checkoutBrands', 'Routable\Service\CheckoutBrandService', 'retrieveLogo'],
        // Webhook endpoints
        'createWebhookEndpoint' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'create'],
        'listWebhookEndpoints' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'list'],
        'getWebhookEndpoint' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'retrieve'],
        'updateWebhookEndpoint' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'update'],
        'deleteWebhookEndpoint' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'delete'],
        'rollWebhookSecret' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'rollSecret'],
        'listWebhookEndpointDeliveries' => ['webhookEndpoints', 'Routable\Service\WebhookEndpointService', 'listDeliveries'],
        // Webhook deliveries
        'getWebhookDelivery' => ['webhookDeliveries', 'Routable\Service\WebhookDeliveryService', 'retrieve'],
        'resendWebhookDelivery' => ['webhookDeliveries', 'Routable\Service\WebhookDeliveryService', 'resend'],
        // Events
        'listEvents' => ['events', 'Routable\Service\EventService', 'list'],
        'getEvent' => ['events', 'Routable\Service\EventService', 'retrieve'],
        'listEventDeliveries' => ['events', 'Routable\Service\EventService', 'listDeliveries'],
        // Account
        'getAccount' => ['account', 'Routable\Service\AccountService', 'retrieve'],
    ];

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function operations(): iterable
    {
        foreach (self::OPERATIONS as $operationId => [$property, $class, $method]) {
            yield $operationId => [$property, $class, $method];
        }
    }

    #[DataProvider('operations')]
    public function testOperationHasAMethod(string $property, string $class, string $method): void
    {
        if (!class_exists($class)) {
            self::markTestIncomplete(\sprintf('%s is not built yet (needs %s::%s()).', $class, $class, $method));
        }

        $reflection = new \ReflectionMethod($class, $method);
        self::assertTrue($reflection->isPublic(), $class . '::' . $method . ' is public');
        self::assertFalse($reflection->isStatic(), $class . '::' . $method . ' is an instance method');

        self::assertTrue(property_exists(RoutableClient::class, $property), 'RoutableClient::$' . $property . ' exists');
        $clientProperty = new \ReflectionProperty(RoutableClient::class, $property);
        self::assertTrue($clientProperty->isPublic() && $clientProperty->isReadOnly(), 'RoutableClient::$' . $property . ' is public readonly');
        $type = $clientProperty->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame($class, $type->getName(), 'RoutableClient::$' . $property . ' is a ' . $class);
    }

    /**
     * The operationIds under the covered tags, leaving out what isn't published (x-internal on the operation or its
     * path), so the backend's source and the published bundle give the same list.
     *
     * @param array<mixed> $spec
     *
     * @return list<string>
     */
    public static function operationsIn(array $spec): array
    {
        $paths = $spec['paths'] ?? [];
        self::assertIsArray($paths);

        $found = [];
        foreach ($paths as $item) {
            if (!\is_array($item) || ($item['x-internal'] ?? false) === true) {
                continue;
            }
            foreach (['get', 'put', 'post', 'delete', 'patch', 'head', 'options', 'trace'] as $method) {
                $op = $item[$method] ?? null;
                if (!\is_array($op) || ($op['x-internal'] ?? false) === true || !\is_string($op['operationId'] ?? null)) {
                    continue;
                }
                $tags = array_filter(\is_array($op['tags'] ?? null) ? $op['tags'] : [], \is_string(...));
                if (array_intersect($tags, self::TAGS) !== []) {
                    $found[] = $op['operationId'];
                }
            }
        }
        sort($found);

        return $found;
    }

    /**
     * The map lists exactly the openapi's operations under the covered tags, so a new endpoint can't go unnoticed.
     */
    public function testMapMatchesTheOpenapi(): void
    {
        $mapped = array_keys(self::OPERATIONS);
        sort($mapped);
        self::assertSame(self::operationsIn(Openapi::spec()), $mapped);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function specs(): iterable
    {
        $op = static fn(string $id, string $tags, string $extra = ''): string => "      operationId: {$id}\n      tags: [{$tags}]\n{$extra}";
        yield 'inline tags' => ["paths:\n  /a:\n    get:\n" . $op('getA', 'Payments'), ['getA']];
        yield 'block tags, as the published bundle writes them' => ["paths:\n  /a:\n    get:\n      operationId: getA\n      tags:\n        - Payments\n", ['getA']];
        yield 'a tag the SDK doesn\'t cover' => ["paths:\n  /a:\n    get:\n" . $op('getA', 'Checkout'), []];
        yield 'one covered tag of several' => ["paths:\n  /a:\n    get:\n" . $op('getA', 'Checkout, Payments'), ['getA']];
        yield 'an x-internal operation' => ["paths:\n  /a:\n    get:\n" . $op('getA', 'Payments', "      x-internal: true\n"), []];
        yield 'an x-internal path' => ["paths:\n  /a:\n    x-internal: true\n    get:\n" . $op('getA', 'Payments'), []];
        yield 'several methods and paths, sorted' => [
            "paths:\n  /b:\n    post:\n" . $op('postB', 'Refunds') . "    delete:\n" . $op('deleteB', 'Refunds') . "  /a:\n    get:\n" . $op('getA', 'Payments'),
            ['deleteB', 'getA', 'postB'],
        ];
        yield 'outbound webhooks aren\'t operations to call' => ["webhooks:\n  payment.succeeded:\n    post:\n" . $op('onPayment', 'Payments') . "paths: {}\n", []];
        yield 'parameters beside the methods' => ["paths:\n  /a:\n    parameters: []\n    get:\n" . $op('getA', 'Payments'), ['getA']];
        yield 'an operation with no tags' => ["paths:\n  /a:\n    get:\n      operationId: getA\n", []];
    }

    /**
     * @param list<string> $want
     */
    #[DataProvider('specs')]
    public function testOperationsInScope(string $yaml, array $want): void
    {
        self::assertSame($want, self::operationsIn(Openapi::parse($yaml)));
    }
}

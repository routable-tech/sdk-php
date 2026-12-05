<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\SavedCardStatus;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\NotFoundException;
use Routable\Http\Response;
use Routable\Internal\Requester;
use Routable\Resource\Customer;
use Routable\Resource\SavedCard;
use Routable\RoutableClient;
use Routable\Service\CustomerService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class CustomerServiceTest extends ApiTestCase
{
    private CustomerService $customers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customers = new CustomerService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testCreate(): void
    {
        $this->http->queueJson(201, Fixture::json('customer_full'));

        $customer = $this->customers->create([
            'email' => 'ada@example.com',
            'name' => 'Ada Lovelace',
            'phone' => '+447700900123',
            'metadata' => ['user_id' => 'user-42', 'tier' => 'gold'],
        ], 'customer-user-42');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/customers', self::pathOf($request->url));
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('customer-user-42', $request->header('Idempotency-Key'));
        self::assertSame([
            'email' => 'ada@example.com',
            'name' => 'Ada Lovelace',
            'phone' => '+447700900123',
            'metadata' => ['user_id' => 'user-42', 'tier' => 'gold'],
        ], $this->http->lastJsonBody());
        self::assertSame('cus_7Lp3xR8kN2vQ5wTy', $customer->id);
    }

    public function testCreateMakesAnIdempotencyKey(): void
    {
        $this->http->queueJson(201, Fixture::json('customer_full'));

        $this->customers->create(['email' => 'ada@example.com']);

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
        self::assertSame(['email' => 'ada@example.com'], $this->http->lastJsonBody());
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('customer_deleted'));

        $customer = $this->customers->retrieve('cus_De1etedCustomer01');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/customers/cus_De1etedCustomer01', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertTrue($customer->isDeleted());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function updates(): iterable
    {
        yield 'set fields' => [['name' => 'Ada King', 'phone' => '+447700900999', 'metadata' => ['tier' => 'platinum']]];
        yield 'clear fields' => [['email' => '', 'name' => '', 'metadata' => []]];
        yield 'set only email' => [['email' => 'ada.king@example.com']];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('updates')]
    public function testUpdate(array $params): void
    {
        $this->http->queueJson(200, Fixture::json('customer_full'));

        /** @phpstan-ignore argument.type (shapes from a provider) */
        $customer = $this->customers->update('cus_7Lp3xR8kN2vQ5wTy', $params);

        $request = $this->http->lastRequest();
        self::assertSame('PATCH', $request->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy', self::pathOf($request->url));
        self::assertNull($request->header('Idempotency-Key'), 'PATCH sends no idempotency key');
        self::assertSame($params, $this->http->lastJsonBody());
        self::assertInstanceOf(Customer::class, $customer);
    }

    public function testUpdateSendsAnEmptyMetadataAsAnObject(): void
    {
        $this->http->queueJson(200, Fixture::json('customer_full'));

        $this->customers->update('cus_7Lp3xR8kN2vQ5wTy', ['metadata' => []]);

        self::assertStringContainsString('"metadata":{}', (string) $this->http->lastRequest()->body);
    }

    public function testDelete(): void
    {
        $this->http->queue(new Response(204));

        $this->customers->delete('cus_7Lp3xR8kN2vQ5wTy');

        $request = $this->http->lastRequest();
        self::assertSame('DELETE', $request->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
    }

    public function testList(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('customer_full'), Fixture::json('customer_deleted')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->customers->list(['limit' => 2, 'email' => 'Ada+Shop@Example.com']);

        self::assertSame('GET', $this->http->lastRequest()->method);
        self::assertSame('/customers?limit=2&email=Ada%2BShop%40Example.com', self::pathOf($this->http->lastRequest()->url));
        self::assertTrue($page->hasMore);
        self::assertSame(['cus_7Lp3xR8kN2vQ5wTy', 'cus_De1etedCustomer01'], array_map(static fn(Customer $c) => $c->id, $page->data));

        $page->nextPage();
        self::assertSame(
            '/customers?starting_after=cus_De1etedCustomer01&limit=2&email=Ada%2BShop%40Example.com',
            self::pathOf($this->http->lastRequest()->url),
        );
    }

    public function testListWithoutParams(): void
    {
        $this->http->queueJson(200, Fixture::page([], false));

        self::assertTrue($this->customers->list()->isEmpty());
        self::assertSame('/customers', self::pathOf($this->http->lastRequest()->url));
    }

    public function testListCards(): void
    {
        $this->http->queueJson(200, Fixture::page([Fixture::json('card_saved'), Fixture::json('card_saved_minimal')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        $page = $this->customers->listCards('cus_7Lp3xR8kN2vQ5wTy', ['limit' => 2]);

        self::assertSame('GET', $this->http->lastRequest()->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy/cards?limit=2', self::pathOf($this->http->lastRequest()->url));
        self::assertSame(['tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'tok_M1n1malSavedCard00000'], array_map(static fn(SavedCard $c) => $c->cardToken, $page->data));

        $page->nextPage();
        self::assertSame(
            '/customers/cus_7Lp3xR8kN2vQ5wTy/cards?starting_after=tok_M1n1malSavedCard00000&limit=2',
            self::pathOf($this->http->lastRequest()->url),
            'the cursor is the last card\'s token',
        );
    }

    public function testRetrieveCard(): void
    {
        $this->http->queueJson(200, Fixture::json('card_saved'));

        $card = $this->customers->retrieveCard('cus_7Lp3xR8kN2vQ5wTy', 'tok_3hT8sK1mQ9wZ2xC4vB7nL0');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy/cards/tok_3hT8sK1mQ9wZ2xC4vB7nL0', self::pathOf($request->url));
        self::assertSame(SavedCardStatus::Active, $card->status);
    }

    public function testRemoveCard(): void
    {
        $this->http->queue(new Response(204));

        $this->customers->removeCard('cus_7Lp3xR8kN2vQ5wTy', 'tok_3hT8sK1mQ9wZ2xC4vB7nL0');

        $request = $this->http->lastRequest();
        self::assertSame('DELETE', $request->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy/cards/tok_3hT8sK1mQ9wZ2xC4vB7nL0', self::pathOf($request->url));
        self::assertNull($request->body);
    }

    public function testUnblockCard(): void
    {
        $this->http->queueJson(200, Fixture::with('card_saved', ['blocked_at' => null]));

        $card = $this->customers->unblockCard('cus_7Lp3xR8kN2vQ5wTy', 'tok_3hT8sK1mQ9wZ2xC4vB7nL0', 'unblock-tok-0001');

        $request = $this->http->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/customers/cus_7Lp3xR8kN2vQ5wTy/cards/tok_3hT8sK1mQ9wZ2xC4vB7nL0/unblock', self::pathOf($request->url));
        self::assertSame('unblock-tok-0001', $request->header('Idempotency-Key'));
        self::assertNull($request->body);
        self::assertFalse($card->isBlocked());
    }

    public function testUnblockCardMakesAnIdempotencyKey(): void
    {
        $this->http->queueJson(200, Fixture::json('card_saved_minimal'));

        $this->customers->unblockCard('cus_7Lp3xR8kN2vQ5wTy', 'tok_M1n1malSavedCard00000');

        self::assertNotNull($this->http->lastRequest()->header('Idempotency-Key'));
    }

    public function testNotFoundIsMapped(): void
    {
        $this->http->queueError(404, 'not_found_error', 'resource_missing');

        $this->expectException(NotFoundException::class);
        $this->customers->retrieveCard('cus_7Lp3xR8kN2vQ5wTy', 'tok_Removed0000000000000');
    }

    /**
     * @return iterable<string, array{\Closure(CustomerService): mixed, string}>
     */
    public static function callsWithEscapedIds(): iterable
    {
        yield 'retrieve' => [static fn(CustomerService $s) => $s->retrieve('cus_1/../../payments?x=1#y'), '/customers/cus_1%2F..%2F..%2Fpayments%3Fx%3D1%23y'];
        yield 'update' => [static fn(CustomerService $s) => $s->update('cus 1', ['name' => 'A']), '/customers/cus%201'];
        yield 'delete' => [static fn(CustomerService $s) => $s->delete('cus/1'), '/customers/cus%2F1'];
        yield 'listCards' => [static fn(CustomerService $s) => $s->listCards('cus?1'), '/customers/cus%3F1/cards'];
        yield 'retrieveCard' => [static fn(CustomerService $s) => $s->retrieveCard('cus/1', 'tok/../x'), '/customers/cus%2F1/cards/tok%2F..%2Fx'];
        yield 'removeCard' => [static fn(CustomerService $s) => $s->removeCard('cus 1', 'tok#1'), '/customers/cus%201/cards/tok%231'];
        yield 'unblockCard' => [static fn(CustomerService $s) => $s->unblockCard('cus 1', 'tok?1'), '/customers/cus%201/cards/tok%3F1/unblock'];
    }

    /**
     * @param \Closure(CustomerService): mixed $call
     */
    #[DataProvider('callsWithEscapedIds')]
    public function testIdsAreEscapedInPaths(\Closure $call, string $path): void
    {
        $this->http->queueJson(200, str_contains($path, '/cards/') ? Fixture::json('card_saved') : (str_ends_with($path, '/cards') ? Fixture::page([], false) : Fixture::json('customer_full')));

        $call($this->customers);

        self::assertSame($path, self::pathOf($this->http->lastRequest()->url));
    }

    /**
     * @return iterable<string, array{\Closure(CustomerService): mixed, string}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(CustomerService $s) => $s->retrieve(''), 'customerId'];
        yield 'update' => [static fn(CustomerService $s) => $s->update(' ', ['name' => 'A']), 'customerId'];
        yield 'delete' => [static fn(CustomerService $s) => $s->delete(''), 'customerId'];
        yield 'listCards' => [static fn(CustomerService $s) => $s->listCards(''), 'customerId'];
        yield 'retrieveCard customer' => [static fn(CustomerService $s) => $s->retrieveCard('', 'tok_1'), 'customerId'];
        yield 'retrieveCard token' => [static fn(CustomerService $s) => $s->retrieveCard('cus_1', ''), 'cardToken'];
        yield 'removeCard token' => [static fn(CustomerService $s) => $s->removeCard('cus_1', ' '), 'cardToken'];
        yield 'unblockCard customer' => [static fn(CustomerService $s) => $s->unblockCard('', 'tok_1'), 'customerId'];
        yield 'unblockCard token' => [static fn(CustomerService $s) => $s->unblockCard('cus_1', ''), 'cardToken'];
    }

    /**
     * @param \Closure(CustomerService): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call, string $name): void
    {
        try {
            $call($this->customers);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`' . $name . '` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

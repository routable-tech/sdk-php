<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Routable\Enum\CardRetention;
use Routable\Exception\InvalidArgumentException;
use Routable\Http\Response;
use Routable\Internal\Requester;
use Routable\RoutableClient;
use Routable\Service\CardService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class CardServiceTest extends ApiTestCase
{
    private CardService $cards;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cards = new CardService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testRetrieve(): void
    {
        $this->http->queueJson(200, Fixture::json('card_vaulted'));

        $card = $this->cards->retrieve('tok_3hT8sK1mQ9wZ2xC4vB7nL0');

        $request = $this->http->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/cards/tok_3hT8sK1mQ9wZ2xC4vB7nL0', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertSame('tok_3hT8sK1mQ9wZ2xC4vB7nL0', $card->token);
        self::assertSame(CardRetention::Persistent, $card->retention);
    }

    public function testDelete(): void
    {
        $this->http->queue(new Response(204));

        $this->cards->delete('tok_3hT8sK1mQ9wZ2xC4vB7nL0');

        $request = $this->http->lastRequest();
        self::assertSame('DELETE', $request->method);
        self::assertSame('/cards/tok_3hT8sK1mQ9wZ2xC4vB7nL0', self::pathOf($request->url));
        self::assertNull($request->body);
        self::assertNull($request->header('Idempotency-Key'));
    }

    public function testIdsAreEscapedInPaths(): void
    {
        $this->http->queueJson(200, Fixture::json('card_vaulted'));
        $this->http->queue(new Response(204));

        $this->cards->retrieve('tok_1/../../customers?x=1#y');
        $this->cards->delete('tok 1');

        self::assertSame('/cards/tok_1%2F..%2F..%2Fcustomers%3Fx%3D1%23y', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/cards/tok%201', self::pathOf($this->http->requests[1]->url));
    }

    /**
     * @return iterable<string, array{\Closure(CardService): mixed}>
     */
    public static function callsWithAnEmptyId(): iterable
    {
        yield 'retrieve' => [static fn(CardService $s) => $s->retrieve('')];
        yield 'delete' => [static fn(CardService $s) => $s->delete(' ')];
    }

    /**
     * @param \Closure(CardService): mixed $call
     */
    #[DataProvider('callsWithAnEmptyId')]
    public function testEmptyIdIsRefusedBeforeSending(\Closure $call): void
    {
        try {
            $call($this->cards);
            self::fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('`cardToken` can\'t be empty.', $e->getMessage());
        }
        self::assertSame([], $this->http->requests);
    }
}

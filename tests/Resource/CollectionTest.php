<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use Routable\Enum\PaymentStatus;
use Routable\Exception\ApiErrorException;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\Payment;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class CollectionTest extends ApiTestCase
{
    public function testPageIsIterableAndCountable(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_a'), self::payment('pay_b')], true));

        $page = $this->routable->payments->list();

        self::assertCount(2, $page);
        self::assertFalse($page->isEmpty());
        self::assertTrue($page->hasMore);
        $ids = [];
        foreach ($page as $i => $payment) {
            $ids[$i] = $payment->id;
        }
        self::assertSame([0 => 'pay_a', 1 => 'pay_b'], $ids);
        self::assertCount(1, $this->http->requests, 'iterating a page never fetches more');
    }

    public function testAutoPagingWalksEveryPageKeepingTheFilters(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_1'), self::payment('pay_2')], true));
        $this->http->queueJson(200, Fixture::page([self::payment('pay_3'), self::payment('pay_4')], true));
        $this->http->queueJson(200, Fixture::page([self::payment('pay_5')], false));

        $page = $this->routable->payments->list(['status' => PaymentStatus::Succeeded, 'limit' => 2, 'customer' => 'cus_1']);
        $ids = array_map(static fn(Payment $p) => $p->id, iterator_to_array($page->autoPaging(), false));

        self::assertSame(['pay_1', 'pay_2', 'pay_3', 'pay_4', 'pay_5'], $ids);
        self::assertSame(
            [
                '/payments?status=succeeded&limit=2&customer=cus_1',
                '/payments?starting_after=pay_2&status=succeeded&limit=2&customer=cus_1',
                '/payments?starting_after=pay_4&status=succeeded&limit=2&customer=cus_1',
            ],
            array_map(fn($r) => self::pathOf($r->url), $this->http->requests),
        );
        self::assertSame(0, $this->http->pending());
    }

    public function testAutoPagingKeysAreSequential(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_1')], true));
        $this->http->queueJson(200, Fixture::page([self::payment('pay_2')], false));

        $keys = [];
        foreach ($this->routable->payments->list()->autoPaging() as $key => $payment) {
            $keys[] = $key;
        }

        self::assertSame([0, 1], $keys);
    }

    public function testAutoPagingReplacesAGivenStartingAfter(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_8')], true));
        $this->http->queueJson(200, Fixture::page([], false));

        iterator_to_array($this->routable->payments->list(['starting_after' => 'pay_7'])->autoPaging());

        self::assertSame('/payments?starting_after=pay_7', self::pathOf($this->http->requests[0]->url));
        self::assertSame('/payments?starting_after=pay_8', self::pathOf($this->http->requests[1]->url));
    }

    public function testAutoPagingIsLazy(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_1'), self::payment('pay_2')], true));
        $this->http->queueJson(200, Fixture::page([self::payment('pay_3')], false));

        foreach ($this->routable->payments->list()->autoPaging() as $payment) {
            if ($payment->id === 'pay_2') {
                break;
            }
        }

        self::assertCount(1, $this->http->requests, 'the next page is fetched only when needed');
    }

    public function testEmptyPageWithHasMoreStops(): void
    {
        $this->http->queueJson(200, Fixture::page([], true));

        $page = $this->routable->payments->list();

        self::assertSame([], iterator_to_array($page->autoPaging()));
        self::assertNull($page->nextPage());
        self::assertCount(1, $this->http->requests);
    }

    public function testNextPage(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_1')], true));
        $this->http->queueJson(200, Fixture::page([self::payment('pay_2')], false));

        $first = $this->routable->payments->list(['limit' => 1]);
        $second = $first->nextPage();

        self::assertNotNull($second);
        self::assertSame('pay_2', $second->data[0]->id);
        self::assertNull($second->nextPage());
        self::assertSame('/payments?starting_after=pay_1&limit=1', self::pathOf($this->http->lastRequest()->url));
    }

    public function testAutoPagingSurfacesAFailingPage(): void
    {
        $this->http->queueJson(200, Fixture::page([self::payment('pay_1')], true));
        $this->http->queueError(500, 'api_error', 'internal_error');

        $seen = [];
        try {
            foreach ($this->client(['max_retries' => 0])->payments->list()->autoPaging() as $payment) {
                $seen[] = $payment->id;
            }
            self::fail('Expected an ApiErrorException.');
        } catch (ApiErrorException) {
            self::assertSame(['pay_1'], $seen);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidPages(): iterable
    {
        yield 'no data' => [['object' => 'list', 'has_more' => false], 'data'];
        yield 'no has_more' => [['object' => 'list', 'data' => []], 'has_more'];
        yield 'invalid item' => [['object' => 'list', 'data' => [['id' => 'pay_1']], 'has_more' => false], 'data[0].status'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPages')]
    public function testInvalidPageNamesTheField(array $body, string $field): void
    {
        $this->http->queueJson(200, $body);

        try {
            $this->routable->payments->list();
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(string $id): array
    {
        return Fixture::with('payment_minimal', ['id' => $id]);
    }
}

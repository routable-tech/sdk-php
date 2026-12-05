<?php

declare(strict_types=1);

namespace Routable\Tests\Service;

use Routable\Enum\DisputeState;
use Routable\Exception\InvalidArgumentException;
use Routable\Exception\NotFoundException;
use Routable\Internal\Requester;
use Routable\Resource\Dispute;
use Routable\Resource\Payment;
use Routable\RoutableClient;
use Routable\Service\DisputeService;
use Routable\Tests\Support\ApiTestCase;
use Routable\Tests\Support\Fixture;

final class DisputeServiceTest extends ApiTestCase
{
    private DisputeService $disputes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disputes = new DisputeService(new Requester(self::API_KEY, RoutableClient::SANDBOX_BASE_URL, $this->http, 2, $this->sleeper));
    }

    public function testReadsEveryField(): void
    {
        $d = Dispute::fromArray(Fixture::json('dispute_full'));

        self::assertSame('dp_4eC39HqLyjWDarjtT1zdp7dc', $d->id);
        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $d->paymentId);
        self::assertSame(DisputeState::Open, $d->state);
        self::assertSame(4999, $d->amount);
        self::assertSame('EUR', $d->currency);
        self::assertSame('fraudulent', $d->reason);
        self::assertSame('stripe', $d->connector);
        self::assertSame('du_1MtJUT2eZvKYlo2C', $d->acquirerReference);
        self::assertNotNull($d->respondBy);
        self::assertNull($d->closedAt);
    }

    public function testReadsOneWithNoPaymentOrReason(): void
    {
        $d = Dispute::fromArray(Fixture::json('dispute_minimal'));

        self::assertNull($d->paymentId);
        self::assertNull($d->reason);
        self::assertNull($d->respondBy);
        self::assertSame(DisputeState::Won, $d->state);
        self::assertNotNull($d->closedAt);
    }

    public function testAStateThisVersionDoesntKnowIsUnknown(): void
    {
        self::assertSame(DisputeState::Unknown, Dispute::fromArray(['state' => 'new'] + Fixture::json('dispute_full'))->state);
    }

    public function testAPaymentCarriesItsDispute(): void
    {
        $payment = Fixture::json('payment_full');
        self::assertNull(Payment::fromArray($payment)->dispute);
        $d = Payment::fromArray(['dispute' => Fixture::json('dispute_full')] + $payment)->dispute;
        self::assertNotNull($d);
        self::assertSame(DisputeState::Open, $d->state);
    }

    public function testRetrieves(): void
    {
        $this->http->queueJson(200, Fixture::json('dispute_full'));

        self::assertSame('dp_4eC39HqLyjWDarjtT1zdp7dc', $this->disputes->retrieve('dp_4eC39HqLyjWDarjtT1zdp7dc')->id);
        self::assertStringEndsWith('/disputes/dp_4eC39HqLyjWDarjtT1zdp7dc', $this->http->lastRequest()->url);
    }

    public function testAnotherAccountsDisputeIsNotFound(): void
    {
        $this->http->queueJson(404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such dispute.']]);

        $this->expectException(NotFoundException::class);
        $this->disputes->retrieve('dp_other');
    }

    public function testAnEmptyIdSendsNothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->disputes->retrieve('');
    }

    public function testListsWithFilters(): void
    {
        $this->http->queueJson(200, ['object' => 'list', 'data' => [Fixture::json('dispute_full')], 'has_more' => false]);

        $page = $this->disputes->list(['state' => 'open', 'limit' => 5]);

        self::assertCount(1, $page->data);
        self::assertStringContainsString('state=open', $this->http->lastRequest()->url);
        self::assertStringContainsString('limit=5', $this->http->lastRequest()->url);
    }
}

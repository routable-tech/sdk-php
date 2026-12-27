<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Routable\Enum\CardBrand;
use Routable\Enum\CardSource;
use Routable\Enum\Connector;
use Routable\Exception\UnexpectedValueException;
use Routable\Log\LogSanitizer;
use Routable\Resource\Payment;
use Routable\Resource\PaymentLinkPayment;
use Routable\RoutableClient;
use Routable\Tests\Support\Fixture;

/**
 * What the API gained by 0.4.1, the same as the Node SDK's 0.4.1: cards_remaining on a payment, how a payment link's
 * payment was paid (card.source, an unknown brand for a way to pay besides a card), and the square connector.
 */
final class SpecSyncTest extends TestCase
{
    public function testAPaymentSaysHowManyCardsAreLeft(): void
    {
        self::assertSame(2, Payment::fromArray(Fixture::with('payment_minimal', ['max_cards' => 3, 'cards_remaining' => 2]))->cardsRemaining);
        self::assertSame(0, Payment::fromArray(Fixture::with('payment_minimal', ['cards_remaining' => 0]))->cardsRemaining);
    }

    public function testTheFullPaymentFixtureCarriesCardsRemaining(): void
    {
        self::assertSame(2, Payment::fromArray(Fixture::json('payment_full'))->cardsRemaining);
    }

    public function testCardsRemainingIsNullFromAnApiBeforeTheField(): void
    {
        self::assertNull(Payment::fromArray(Fixture::with('payment_minimal', [], ['cards_remaining']))->cardsRemaining);
    }

    public function testCardsRemainingMustBeANumber(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['cards_remaining' => '2']));
    }

    public function testCardsRemainingIsKeptInLogs(): void
    {
        self::assertSame(['max_cards' => 3, 'cards_remaining' => 2], LogSanitizer::body(['max_cards' => 3, 'cards_remaining' => 2]));
    }

    public function testALinksPaymentSaysHowItWasPaid(): void
    {
        $byCard = PaymentLinkPayment::fromArray(Fixture::json('payment_link_payment'));
        self::assertSame(CardSource::Entered, $byCard->card?->source);

        $byMethod = PaymentLinkPayment::fromArray(Fixture::with('payment_link_payment', ['card' => ['brand' => 'unknown', 'last4' => '', 'source' => 'ideal']]));
        self::assertSame(CardSource::Ideal, $byMethod->card?->source);
        self::assertSame(CardBrand::Unknown, $byMethod->card->brand);
        self::assertSame('', $byMethod->card->last4);
    }

    public function testALinksPaymentSourceIsNullFromAnApiBeforeTheField(): void
    {
        $p = PaymentLinkPayment::fromArray(Fixture::with('payment_link_payment', ['card' => ['brand' => 'visa', 'last4' => '4242']]));
        self::assertNull($p->card?->source);
    }

    public function testALinksPaymentSourceAddedLaterReadsAsUnknown(): void
    {
        $p = PaymentLinkPayment::fromArray(Fixture::with('payment_link_payment', ['card' => ['brand' => 'unknown', 'last4' => '', 'source' => 'pix']]));
        self::assertSame(CardSource::Unknown, $p->card?->source);
    }

    public function testSquareIsAConnector(): void
    {
        self::assertSame('square', Connector::fromApi('square')->value);
        self::assertSame('Square', Connector::fromApi('square')->name);
    }

    public function testTheVersionIsTheNodeSdks(): void
    {
        self::assertSame('0.4.1', RoutableClient::VERSION);
    }
}

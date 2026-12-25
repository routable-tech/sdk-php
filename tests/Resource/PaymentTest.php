<?php

declare(strict_types=1);

namespace Routable\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Routable\Enum\AttemptStatus;
use Routable\Enum\AuthenticationFlow;
use Routable\Enum\AuthenticationResult;
use Routable\Enum\CancellationReason;
use Routable\Enum\CaptureMode;
use Routable\Enum\CardBrand;
use Routable\Enum\CardFunding;
use Routable\Enum\CardOutcome;
use Routable\Enum\CardSource;
use Routable\Enum\CardUsage;
use Routable\Enum\Connector;
use Routable\Enum\DeclineAdvice;
use Routable\Enum\DeclineCategory;
use Routable\Enum\FailureCode;
use Routable\Enum\MitReason;
use Routable\Enum\Mode;
use Routable\Enum\OperationType;
use Routable\Enum\PaymentStatus;
use Routable\Enum\PaymentType;
use Routable\Enum\PayMethod;
use Routable\Enum\SkipReason;
use Routable\Exception\UnexpectedValueException;
use Routable\Resource\BillingAddress;
use Routable\Resource\LatePayment;
use Routable\Resource\Payment;
use Routable\Resource\PaymentCard;
use Routable\Tests\Support\Fixture;

final class PaymentTest extends TestCase
{
    public function testLockPaymentMethodIsFalseUnlessSentTrue(): void
    {
        self::assertTrue(Payment::fromArray(Fixture::with('payment_created', ['lock_payment_method' => true]))->lockPaymentMethod);
        self::assertFalse(Payment::fromArray(Fixture::with('payment_created', ['lock_payment_method' => false]))->lockPaymentMethod);
        self::assertFalse(Payment::fromArray(Fixture::json('payment_created'))->lockPaymentMethod, 'an API that does not say');
    }

    public function testFullPayment(): void
    {
        $data = Fixture::json('payment_full');
        $p = Payment::fromArray($data);

        self::assertSame('pay_9xK2mN4pQ7rS1tUv', $p->id);
        self::assertSame(PaymentStatus::PartiallyRefunded, $p->status);
        self::assertSame(4999, $p->amount);
        self::assertSame('EUR', $p->currency);
        self::assertSame(CaptureMode::Automatic, $p->captureMode);
        self::assertSame(PaymentType::OneOff, $p->type);
        self::assertSame(Mode::Pro, $p->mode);
        self::assertNull($p->paymentLink);
        self::assertNull($p->mitReason);
        self::assertSame('cus_7Lp3xR8kN2vQ5wTy', $p->customer);
        self::assertSame('ada@example.com', $p->customerDetails?->email);
        self::assertSame('Ada Lovelace', $p->customerDetails->name);
        self::assertTrue($p->saveCard);
        self::assertSame(CardUsage::Recurring, $p->cardUsage);
        self::assertSame(3, $p->maxCards);
        self::assertSame('rp_9xK2mN4pQ7rS1tUv3wY6zB8c', $p->routingProfile);
        self::assertSame('cb_4Hq8mN2pQ7rS1tUv3wY6zB8c', $p->checkoutBrand);
        self::assertSame('mid_backup01', $p->approvedMid);
        self::assertSame(4321, $p->baseAmount);
        self::assertSame('GBP', $p->baseCurrency);
        self::assertSame(0.8643728746, $p->exchangeRate);
        self::assertSame(4999, $p->amountCaptured);
        self::assertSame(1000, $p->amountRefunded);
        self::assertSame('Order #1001', $p->description);
        self::assertFalse($p->livemode);
        self::assertSame(['order_id' => '1001', 'channel' => 'web'], $p->metadata);
        self::assertSame('2026-10-11T09:30:00+00:00', $p->createdAt->format(\DATE_ATOM));
        self::assertNull($p->nextAction);
        self::assertNull($p->decline);
        self::assertNull($p->failureCode);
        self::assertNull($p->failureMessage);
        self::assertNull($p->cancellationReason);
        self::assertNull($p->clientSecret);
        self::assertSame($data, $p->raw);

        // manual capture
        self::assertSame('2026-10-18T09:32:32+00:00', $p->captureBefore?->format(\DATE_ATOM));
        self::assertNotNull($p->pendingOperation);
        self::assertSame(OperationType::Capture, $p->pendingOperation->type);
        self::assertSame(2500, $p->pendingOperation->amount);
        self::assertSame('2026-10-11T09:40:00+00:00', $p->pendingOperation->requestedAt->format(\DATE_ATOM));
        self::assertNotNull($p->lastOperationError);
        self::assertSame(OperationType::Cancel, $p->lastOperationError->type);
        self::assertSame('05', $p->lastOperationError->code);
        self::assertSame('Do not honor', $p->lastOperationError->message);
        self::assertSame('2026-10-11T09:35:00+00:00', $p->lastOperationError->createdAt->format(\DATE_ATOM));

        // checkout
        self::assertNotNull($p->checkout);
        self::assertNull($p->checkout->url);
        self::assertSame('https://shop.example.com/return', $p->checkout->returnUrl);
        self::assertSame('https://shop.example.com/cart', $p->checkout->cancelUrl);
        self::assertSame('2026-10-11T10:00:00+00:00', $p->checkout->expiresAt->format(\DATE_ATOM));

        // approved card
        self::assertNotNull($p->card);
        self::assertSame('tok_3hT8sK1mQ9wZ2xC4vB7nL0', $p->card->token);
        self::assertSame(CardBrand::Visa, $p->card->brand);
        self::assertSame('424242', $p->card->bin);
        self::assertSame('4242', $p->card->last4);
        self::assertSame(12, $p->card->expMonth);
        self::assertSame(2030, $p->card->expYear);
        self::assertSame('GB', $p->card->issuerCountry);
        self::assertSame(CardFunding::Credit, $p->card->funding);

        // cards
        self::assertCount(2, $p->cards);
        [$first, $second] = $p->cards;
        self::assertSame(1, $first->seq);
        self::assertSame(CardSource::Entered, $first->source);
        self::assertSame(CardOutcome::Declined, $first->outcome);
        self::assertNull($first->token);
        self::assertSame(CardBrand::Mastercard, $first->brand);
        self::assertSame(CardFunding::Debit, $first->funding);
        self::assertNull($first->issuerCountry);
        self::assertSame(DeclineCategory::HardDecline, $first->decline?->category);
        self::assertSame(DeclineAdvice::UpdateCard, $first->decline->advice);
        self::assertSame('54', $first->decline->code);
        self::assertSame('The card has expired.', $first->decline->message);
        self::assertSame(['mid_4Gh7kL2mN9pQ3rTx8vW1yZ5a'], $first->routePlan);
        self::assertSame('2026-10-11T09:31:00.123456+00:00', $first->submittedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(CardOutcome::Approved, $second->outcome);
        self::assertSame('tok_3hT8sK1mQ9wZ2xC4vB7nL0', $second->token);
        self::assertNull($second->decline);
        self::assertSame(['mid_4Gh7kL2mN9pQ3rTx8vW1yZ5a', 'mid_backup01'], $second->routePlan);

        // attempts
        self::assertCount(3, $p->attempts);
        $declined = $p->attempts[0];
        self::assertSame('att_1aB2cD3eF4gH5iJ6', $declined->id);
        self::assertSame(1, $declined->seq);
        self::assertSame(1, $declined->cardSeq);
        self::assertSame(Connector::TestGateway, $declined->connector);
        self::assertSame(AttemptStatus::Declined, $declined->status);
        self::assertSame(DeclineCategory::HardDecline, $declined->category);
        self::assertSame('54', $declined->code);
        self::assertSame('Expired card', $declined->message);
        self::assertNull($declined->authCode);
        self::assertNull($declined->authentication);
        self::assertSame(212, $declined->latencyMs);
        self::assertSame('EU cards', $declined->routingRule);
        self::assertNull($p->attempts[1]->routingRule); // no rule known
        self::assertNull($p->attempts[2]->routingRule); // an older payment, sent without the field
        self::assertSame('2026-10-11T09:31:01+00:00', $declined->completedAt?->format(\DATE_ATOM));
        self::assertSame('2026-10-11T10:00:00+00:00', $declined->latePayment?->receivedAt->format(\DATE_ATOM));
        self::assertSame('pi_late', $declined->latePayment->gatewayReference);
        self::assertNull($p->attempts[2]->latePayment);
        $approved = $p->attempts[2];
        self::assertSame(Connector::Nmi, $approved->connector);
        self::assertSame(AttemptStatus::Approved, $approved->status);
        self::assertSame('A1B2C3', $approved->authCode);
        self::assertSame('381234567890123', $approved->networkTransactionId);
        self::assertSame(AuthenticationFlow::Challenge, $approved->authentication?->flow);
        self::assertSame(AuthenticationResult::Authenticated, $approved->authentication->result);

        // skipped MIDs
        self::assertCount(2, $p->skippedMids);
        self::assertSame('mid_eurOnly', $p->skippedMids[0]->mid);
        self::assertSame(SkipReason::UnsupportedCurrency, $p->skippedMids[0]->reason);
        self::assertSame(SkipReason::Disabled, $p->skippedMids[1]->reason);
    }

    public function testItems(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_full'));

        self::assertCount(3, $p->items);
        [$shirt, $shipping, $coupon] = $p->items;
        self::assertSame('Blue T-shirt', $shirt->name);
        self::assertSame('TS-BLU-M', $shirt->sku);
        self::assertSame(2, $shirt->quantity);
        self::assertSame(2000, $shirt->unitAmount);
        self::assertSame(4000, $shirt->total());
        self::assertSame(['name' => 'Blue T-shirt', 'sku' => 'TS-BLU-M', 'quantity' => 2, 'unit_amount' => 2000], $shirt->raw);
        self::assertNull($shipping->sku);
        self::assertSame(-400, $coupon->unitAmount);
        self::assertSame(-400, $coupon->total());
        self::assertSame($p->amount, array_sum(array_map(static fn($i) => $i->total(), $p->items)), 'the lines add up to the amount');
    }

    public function testItemsMayBeAbsentOrEmpty(): void
    {
        self::assertSame([], Payment::fromArray(Fixture::with('payment_minimal', ['items' => []]))->items);
        self::assertSame([], Payment::fromArray(Fixture::with('payment_minimal', [], ['items']))->items, 'items is optional and defaults to empty');
    }

    public function testItemOfTheWrongShape(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['items' => [['name' => 'Socks', 'quantity' => '1', 'unit_amount' => 100]]]));
    }

    public function testItemWithoutAName(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['items' => [['quantity' => 1, 'unit_amount' => 100]]]));
    }

    public function testMinimalPayment(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_minimal'));

        self::assertSame('pay_Min1mal000000000', $p->id);
        self::assertSame(PaymentStatus::Processing, $p->status);
        self::assertSame(CaptureMode::Manual, $p->captureMode);
        self::assertSame(PaymentType::Mit, $p->type);
        self::assertTrue($p->livemode);
        self::assertSame([], $p->cards);
        self::assertSame([], $p->attempts);
        self::assertSame([], $p->skippedMids, 'skipped_mids is optional and defaults to empty');
        self::assertSame([], $p->metadata, 'metadata is optional and defaults to empty');
        self::assertFalse($p->saveCard, 'save_card is optional and defaults to false');
        self::assertSame(Mode::Pro, $p->mode);
        foreach (['nextAction', 'mitReason', 'customer', 'paymentLink', 'customerDetails', 'cardUsage', 'checkout', 'clientSecret', 'card', 'decline', 'cancellationReason', 'routingProfile', 'checkoutBrand', 'approvedMid', 'baseAmount', 'baseCurrency', 'exchangeRate', 'failureCode', 'failureMessage', 'description', 'captureBefore', 'pendingOperation', 'lastOperationError'] as $property) {
            self::assertNull($p->{$property}, $property);
        }
    }

    /**
     * amount_received: what the payment has received in minor units of its currency; null when coins arrived that the
     * gateway gave no value for, and when talking to an API from before the field.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, int|null}>
     */
    public static function amountsReceived(): iterable
    {
        yield 'captured' => [['amount_received' => 4999], [], 4999];
        yield 'overpaid crypto' => [['amount_received' => 5980], [], 5980];
        yield 'nothing yet' => [['amount_received' => 0], [], 0];
        yield 'no value for the coins' => [['amount_received' => null], [], null];
        yield 'an API from before it' => [[], ['amount_received'], null];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $without
     */
    #[DataProvider('amountsReceived')]
    public function testAmountReceived(array $fields, array $without, ?int $expected): void
    {
        self::assertSame($expected, Payment::fromArray(Fixture::with('payment_minimal', $fields, $without))->amountReceived);
    }

    public function testAmountReceivedOfTheWrongShape(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['amount_received' => '4999']));
    }

    /**
     * amount_remaining: what a partially_paid payment still lacks; null for any other status and for an API from
     * before the field.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, int|null}>
     */
    public static function amountsRemaining(): iterable
    {
        yield 'partly paid' => [['status' => 'partially_paid', 'amount_received' => 3000, 'amount_remaining' => 1999], [], 1999];
        yield 'any other status' => [['amount_remaining' => null], [], null];
        yield 'an API from before it' => [[], ['amount_remaining'], null];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $without
     */
    #[DataProvider('amountsRemaining')]
    public function testAmountRemaining(array $fields, array $without, ?int $expected): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', $fields, $without));
        self::assertSame($expected, $p->amountRemaining);
        if ($expected !== null) {
            self::assertSame(PaymentStatus::PartiallyPaid, $p->status);
        }
    }

    public function testLatePaymentAmountReceived(): void
    {
        self::assertSame(4999, self::lateAmount(['amount_received' => 4999]));
        self::assertNull(self::lateAmount(['amount_received' => null]), 'the gateway gave no value');
        self::assertNull(self::lateAmount([]), 'an API from before it');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function lateAmount(array $fields): ?int
    {
        return LatePayment::fromArray(array_merge(['received_at' => '2026-10-11T10:00:00Z'], $fields))->amountReceived;
    }

    public function testManualCaptureFieldsMayBeAbsent(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [], ['capture_before', 'pending_operation', 'last_operation_error']));

        self::assertNull($p->captureBefore);
        self::assertNull($p->pendingOperation);
        self::assertNull($p->lastOperationError);
    }

    public function testModeIsProWhenNotSent(): void
    {
        self::assertSame(Mode::Pro, Payment::fromArray(Fixture::with('payment_minimal', [], ['mode']))->mode, 'an API from before modes');
    }

    public function testLitePayment(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [
            'mode' => 'lite',
            'cards' => [[
                'seq' => 1,
                'source' => 'apple_pay',
                'outcome' => 'processing',
                'token' => null,
                'brand' => 'unknown',
                'bin' => '',
                'last4' => '',
                'exp_month' => 0,
                'exp_year' => 0,
                'route_plan' => ['mid_stripe01'],
                'submitted_at' => '2026-11-04T09:00:00Z',
            ]],
        ]));

        self::assertSame(Mode::Lite, $p->mode);
        $card = $p->cards[0];
        self::assertSame(CardSource::ApplePay, $card->source);
        self::assertSame(CardBrand::Unknown, $card->brand, 'until the gateway says what paid');
        self::assertSame('', $card->bin);
        self::assertSame('', $card->last4);
        self::assertSame(0, $card->expMonth);
        self::assertSame(0, $card->expYear);
        self::assertNull($card->token);
    }

    public function testPaymentFromAPaymentLink(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_created', [
            'payment_link' => 'plink_5Rt8mN2pQ7rS1tUv3wY6zB8c',
            'checkout' => ['expires_at' => '2026-10-11T10:00:00Z'],
        ]));

        self::assertSame('plink_5Rt8mN2pQ7rS1tUv3wY6zB8c', $p->paymentLink);
        self::assertNotNull($p->checkout);
        self::assertNull($p->checkout->returnUrl, 'a payment link\'s payments have no return_url: the page shows the result');
        self::assertNull($p->checkout->cancelUrl);
        self::assertNull($p->checkout->url);
        self::assertSame('2026-10-11T10:00:00+00:00', $p->checkout->expiresAt->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string|bool|null}>
     */
    public static function integrations(): iterable
    {
        yield 'payment page' => ['redirect'];
        yield 'card fields' => ['elements'];
        yield 'card-token payment' => [null];
        yield 'unknown' => ['iframe'];
        yield 'not a string' => [true];
    }

    /**
     * Where a card was entered is Routable's risk management, never the API's: a card has no `integration`, and one an
     * older API still sends is only on `raw`, whatever its value.
     */
    #[DataProvider('integrations')]
    public function testCardsDontSayWhereTheyWereEntered(string|bool|null $value): void
    {
        self::assertFalse((new \ReflectionClass(PaymentCard::class))->hasProperty('integration'));
        self::assertFileDoesNotExist(__DIR__ . '/../../src/Enum/CardIntegration.php');

        $data = Fixture::set(Fixture::json('payment_full'), 'cards.0.integration', $value);

        self::assertSame($value, Payment::fromArray($data)->cards[0]->raw['integration']);
    }

    /**
     * @return iterable<string, array{string, Connector}>
     */
    public static function connectors(): iterable
    {
        yield 'test_gateway' => ['test_gateway', Connector::TestGateway];
        yield 'nmi' => ['nmi', Connector::Nmi];
        yield 'adyen' => ['adyen', Connector::Adyen];
        yield 'stripe' => ['stripe', Connector::Stripe];
        yield 'airwallex' => ['airwallex', Connector::Airwallex];
        yield 'whop' => ['whop', Connector::Whop];
        yield 'paypal' => ['paypal', Connector::PayPal];
    }

    #[DataProvider('connectors')]
    public function testConnectorsAreKnown(string $value, Connector $expected): void
    {
        $data = Fixture::set(Fixture::json('payment_full'), 'attempts.0.connector', $value);

        self::assertSame($expected, Payment::fromArray($data)->attempts[0]->connector);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, PayMethod|null}>
     */
    public static function paymentMethods(): iterable
    {
        yield 'card only' => [['payment_method' => 'card'], PayMethod::Card];
        yield 'paypal' => [['payment_method' => 'paypal'], PayMethod::PayPal];
        yield 'klarna' => [['payment_method' => 'klarna'], PayMethod::Klarna];
        yield 'one this version does not know' => [['payment_method' => 'cash_app'], PayMethod::Unknown];
        yield 'null: none' => [['payment_method' => null], null];
        yield 'left out: none' => [[], null];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('paymentMethods')]
    public function testPaymentMethod(array $fields, ?PayMethod $expected): void
    {
        self::assertSame($expected, Payment::fromArray(Fixture::with('payment_minimal', $fields))->paymentMethod);
    }

    public function testBillingAddress(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['billing_address' => [
            'line1' => 'Keizersgracht 1', 'line2' => null, 'city' => 'Amsterdam', 'region' => null, 'postal_code' => '1015 CJ', 'country' => 'NL',
        ]]));

        self::assertInstanceOf(BillingAddress::class, $p->billingAddress);
        self::assertSame('Keizersgracht 1', $p->billingAddress->line1);
        self::assertNull($p->billingAddress->line2);
        self::assertSame('Amsterdam', $p->billingAddress->city);
        self::assertNull($p->billingAddress->region);
        self::assertSame('1015 CJ', $p->billingAddress->postalCode);
        self::assertSame('NL', $p->billingAddress->country);
        self::assertSame('NL', $p->billingAddress->raw['country']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function noBillingAddress(): iterable
    {
        yield 'null' => [['billing_address' => null]];
        yield 'left out (an older API)' => [[]];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('noBillingAddress')]
    public function testNoBillingAddress(array $fields): void
    {
        self::assertNull(Payment::fromArray(Fixture::with('payment_minimal', $fields))->billingAddress);
    }

    public function testABillingAddressWithoutACountryIsRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['billing_address' => ['line1' => 'x']]));
    }

    public function testACardPaidByPayPal(): void
    {
        $data = Fixture::set(Fixture::json('payment_full'), 'cards.0.source', 'paypal');

        self::assertSame(CardSource::PayPal, Payment::fromArray($data)->cards[0]->source);
    }

    public function testPendingCancelHasNoAmount(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [
            'status' => 'requires_capture',
            'capture_before' => '2026-10-18T08:00:00Z',
            'pending_operation' => ['type' => 'cancel', 'requested_at' => '2026-10-11T08:05:00Z'],
        ]));

        self::assertSame(PaymentStatus::RequiresCapture, $p->status);
        self::assertSame(OperationType::Cancel, $p->pendingOperation?->type);
        self::assertNull($p->pendingOperation->amount);
        self::assertSame('2026-10-11T08:05:00+00:00', $p->pendingOperation->requestedAt->format(\DATE_ATOM));
    }

    public function testOperationErrorWithoutAMessage(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [
            'status' => 'requires_capture',
            'last_operation_error' => ['type' => 'capture', 'code' => 'declined', 'message' => null, 'created_at' => '2026-10-11T08:06:00Z'],
        ]));

        self::assertSame(OperationType::Capture, $p->lastOperationError?->type);
        self::assertSame('declined', $p->lastOperationError->code);
        self::assertNull($p->lastOperationError->message);
        self::assertSame('2026-10-11T08:06:00+00:00', $p->lastOperationError->createdAt->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cancellationReasons(): iterable
    {
        yield 'authorization_expired' => ['authorization_expired'];
        yield 'requested_by_merchant' => ['requested_by_merchant'];
        yield 'link_canceled' => ['link_canceled'];
    }

    #[DataProvider('cancellationReasons')]
    public function testCancellationReasonsAreKnown(string $reason): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'canceled', 'cancellation_reason' => $reason]));

        self::assertSame($reason, $p->cancellationReason?->value);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?string, 2: ?string, 3: ?string}>
     */
    public static function customerDetails(): array
    {
        return [
            'the page\'s'            => [['email' => 'ada@example.com', 'name' => 'Ada Lovelace', 'phone' => null], 'ada@example.com', 'Ada Lovelace', null],
            'sent, a name and phone' => [['email' => null, 'name' => 'Ada', 'phone' => '+447946095800'], null, 'Ada', '+447946095800'],
            'before phone was sent'  => [['email' => 'ada@example.com', 'name' => null], 'ada@example.com', null, null],
        ];
    }

    /**
     * customer_details as sent with customer.create false: each detail may be null.
     *
     * @param array<string, mixed> $details
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('customerDetails')]
    public function testCustomerDetails(array $details, ?string $email, ?string $name, ?string $phone): void
    {
        $data                     = Fixture::json('payment_created');
        $data['customer_details'] = $details;
        $p                        = Payment::fromArray($data);

        self::assertSame($email, $p->customerDetails?->email);
        self::assertSame($name, $p->customerDetails?->name);
        self::assertSame($phone, $p->customerDetails?->phone);
    }

    public function testCreatedHostedPayment(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_created'));

        self::assertSame(PaymentStatus::RequiresPaymentMethod, $p->status);
        self::assertSame('https://pay.routable.sh/p/pay_Cr3atedHosted0001#pcs_SuperSecretClientSecret123', $p->checkout?->url);
        self::assertSame('pcs_SuperSecretClientSecret123', $p->clientSecret);
        self::assertNull($p->customerDetails, 'null customer_details reads as null');
        self::assertNull($p->checkoutBrand);
        self::assertNull($p->baseAmount);
        self::assertNull($p->exchangeRate);
        self::assertSame([], $p->metadata, 'an empty metadata object');
    }

    public function testFailedCardTokenPayment(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_failed_mit'));

        self::assertSame(PaymentStatus::Failed, $p->status);
        self::assertTrue($p->status->isTerminal());
        self::assertSame(MitReason::Recurring, $p->mitReason);
        self::assertSame(FailureCode::CascadeExhausted, $p->failureCode);
        self::assertSame('Every eligible MID declined the card.', $p->failureMessage);
        self::assertSame(DeclineAdvice::RetryLater, $p->decline?->advice);
        self::assertSame(CardSource::SavedCard, $p->cards[0]->source);
        self::assertNull($p->attempts[0]->completedAt);
        self::assertNull($p->attempts[0]->latencyMs);
    }

    public function testCaptureFailed(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [
            'status' => 'failed',
            'failure_code' => 'capture_failed',
            'last_operation_error' => ['type' => 'capture', 'code' => '12', 'message' => 'Invalid transaction', 'created_at' => '2026-10-27T09:01:00Z'],
        ]));

        self::assertSame(FailureCode::CaptureFailed, $p->failureCode);
        self::assertSame('12', $p->lastOperationError?->code);
    }

    public function testRequiresActionAndCancellation(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', [
            'status' => 'requires_action',
            'next_action' => ['type' => 'three_d_secure', 'expires_at' => '2026-10-11T08:10:00+02:00'],
        ]));
        self::assertSame(PaymentStatus::RequiresAction, $p->status);
        self::assertFalse($p->status->isTerminal());
        self::assertSame('three_d_secure', $p->nextAction?->type);
        self::assertSame('2026-10-11T06:10:00+00:00', $p->nextAction->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));

        $canceled = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'canceled', 'cancellation_reason' => 'link_canceled']));
        self::assertSame(CancellationReason::LinkCanceled, $canceled->cancellationReason);
    }

    public function testCardFieldsPaymentWaitingFor3ds(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_card_fields'));

        self::assertSame(PaymentStatus::RequiresAction, $p->status);
        self::assertSame(PaymentType::OneOff, $p->type);
        self::assertSame(1, $p->maxCards, 'one card: after a decline, a new token and a new payment');
        self::assertNull($p->clientSecret);
        self::assertNull($p->customerDetails);
        self::assertNull($p->checkout?->url, 'no payment page');
        self::assertSame('https://shop.example.com/checkout/return', $p->checkout?->returnUrl);
        self::assertSame('three_d_secure', $p->nextAction?->type);
        self::assertSame('https://acs.example-bank.test/challenge?session=Acs0Session0Mock', $p->nextAction->url);
        self::assertSame(CardSource::Entered, $p->cards[0]->source);
        self::assertNull($p->cards[0]->token, 'not saved');
        self::assertNull($p->card);
    }

    public function testCardFieldsPaymentSavedTheCard(): void
    {
        $tok = 'tok_3hT8sK1mQ9wZ2xC4vB7nL0';
        $card = ['token' => $tok, 'brand' => 'visa', 'bin' => '40000000', 'last4' => '3220', 'exp_month' => 12, 'exp_year' => 2030];
        $data = Fixture::with('payment_card_fields', [
            'status' => 'succeeded',
            'customer' => 'cus_7Lp3xR8kN2vQ5wTy',
            'save_card' => true,
            'card_usage' => 'recurring',
            'card' => $card,
        ], ['next_action']);
        $p = Payment::fromArray(Fixture::set($data, 'cards.0.token', $tok));

        self::assertSame(PaymentStatus::Succeeded, $p->status);
        self::assertNull($p->nextAction);
        self::assertTrue($p->saveCard);
        self::assertSame($tok, $p->card?->token, 'the vault card behind the otok_, now saved');
        self::assertSame($tok, $p->cards[0]->token);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, string|null}>
     */
    public static function nextActions(): iterable
    {
        yield 'a card-fields payment, with its URL' => [['type' => 'three_d_secure', 'url' => 'https://acs.test/c', 'expires_at' => '2026-11-05T10:10:00Z'], 'https://acs.test/c'];
        yield 'a hosted payment, without one' => [['type' => 'three_d_secure', 'expires_at' => '2026-11-05T10:10:00Z'], null];
        yield 'a null URL' => [['type' => 'three_d_secure', 'url' => null, 'expires_at' => '2026-11-05T10:10:00Z'], null];
    }

    /**
     * @param array<string, mixed> $nextAction
     */
    #[DataProvider('nextActions')]
    public function testNextActionUrl(array $nextAction, ?string $want): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'requires_action', 'next_action' => $nextAction]));

        self::assertSame($want, $p->nextAction?->url);
    }

    public function testNextActionVoucher(): void
    {
        $voucher = ['payment_method' => 'multibanco', 'entity' => '11249', 'reference' => '123 456 789', 'amount' => 4999, 'currency' => 'EUR',
            'expires_at' => '2026-11-12T10:00:00Z', 'url' => 'https://go.routable.tech/go/Vq3mY2xN8bR5tK1wE7uH0aPz4LcD6sJf'];
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'requires_action',
            'next_action' => ['type' => 'voucher', 'expires_at' => '2026-11-16T10:00:00Z', 'voucher' => $voucher]]));

        $v = $p->nextAction?->voucher;
        self::assertSame('voucher', $p->nextAction?->type);
        self::assertSame(PayMethod::Multibanco, $v?->paymentMethod);
        self::assertSame('11249', $v->entity);
        self::assertSame('123 456 789', $v->reference);
        self::assertSame(4999, $v->amount);
        self::assertSame('EUR', $v->currency);
        self::assertSame('2026-11-12T10:00:00+00:00', $v->expiresAt->format(\DATE_ATOM));
        self::assertSame($voucher['url'], $v->url, 'our go link, nothing secret');

        $bare = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'requires_action',
            'next_action' => ['type' => 'voucher', 'expires_at' => '2026-11-16T10:00:00Z', 'voucher' => ['entity' => null, 'url' => null] + $voucher]]));
        self::assertNull($bare->nextAction?->voucher?->entity);
        self::assertNull($bare->nextAction?->voucher?->url);
        self::assertNull(Payment::fromArray(Fixture::with('payment_minimal', ['next_action' => ['type' => 'three_d_secure', 'expires_at' => '2026-11-05T10:10:00Z']]))->nextAction?->voucher);
    }

    public function testNextActionCrypto(): void
    {
        $transfer = ['coin' => 'xrp', 'network' => 'xrp', 'address' => 'rXYZabc', 'memo' => '1234567', 'amount' => '25.104', 'price_amount' => 4999,
            'price_currency' => 'USD', 'expires_at' => '2026-11-16T10:20:00Z', 'received_amount' => null];
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'requires_action',
            'next_action' => ['type' => 'crypto', 'expires_at' => '2026-11-16T10:20:00Z', 'crypto' => $transfer]]));

        $c = $p->nextAction?->crypto;
        self::assertSame('crypto', $p->nextAction?->type);
        self::assertNull($p->nextAction->url, 'sent from the payment page: no link');
        self::assertSame('xrp', $c?->coin);
        self::assertSame('xrp', $c->network);
        self::assertSame('rXYZabc', $c->address);
        self::assertSame('1234567', $c->memo);
        self::assertSame('25.104', $c->amount, 'a decimal string, never a float');
        self::assertSame(4999, $c->priceAmount);
        self::assertSame('USD', $c->priceCurrency);
        self::assertSame('2026-11-16T10:20:00+00:00', $c->expiresAt->format(\DATE_ATOM));
        self::assertNull($c->receivedAmount);
        self::assertNull($p->nextAction->voucher);

        $bare = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'requires_action',
            'next_action' => ['type' => 'crypto', 'expires_at' => '2026-11-16T10:20:00Z', 'crypto' => ['network' => null, 'memo' => null] + $transfer]]));
        self::assertNull($bare->nextAction?->crypto?->network);
        self::assertNull($bare->nextAction?->crypto?->memo);
        self::assertNull(Payment::fromArray(Fixture::with('payment_minimal', ['next_action' => ['type' => 'three_d_secure', 'expires_at' => '2026-11-05T10:10:00Z']]))->nextAction?->crypto);
    }

    /**
     * Coins seen: processing with no next action, the attempt saying what arrived; then paid, or partly paid when they
     * were worth less than the price (with what they're worth and when they arrived).
     */
    public function testCryptoPayment(): void
    {
        $card = ['seq' => 1, 'source' => 'crypto', 'outcome' => 'processing', 'token' => null, 'brand' => 'unknown', 'bin' => '', 'last4' => '',
            'exp_month' => 0, 'exp_year' => 0, 'route_plan' => ['mid_np01'], 'submitted_at' => '2026-11-16T10:00:00Z', 'coin' => 'usdttrc20'];
        $sent = ['coin' => 'usdttrc20', 'network' => 'trx', 'address' => 'TXYZabc123', 'memo' => null, 'amount' => '25.104',
            'received_amount' => '25.104', 'transaction_hash' => null, 'underpaid' => false];
        $attempt = ['id' => 'att_1', 'seq' => 1, 'card_seq' => 1, 'mid' => 'mid_np01', 'connector' => 'nowpayments', 'status' => 'requires_action',
            'created_at' => '2026-11-16T10:00:00Z', 'crypto' => $sent];
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'processing', 'payment_method' => 'crypto', 'cards' => [$card], 'attempts' => [$attempt]]));

        self::assertSame(PaymentStatus::Processing, $p->status);
        self::assertNull($p->nextAction);
        self::assertSame(PayMethod::Crypto, $p->paymentMethod);
        self::assertSame(CardSource::Crypto, $p->cards[0]->source);
        self::assertSame('usdttrc20', $p->cards[0]->coin);
        $a = $p->attempts[0];
        self::assertSame(Connector::NowPayments, $a->connector);
        self::assertSame('usdttrc20', $a->crypto?->coin);
        self::assertSame('trx', $a->crypto->network);
        self::assertSame('TXYZabc123', $a->crypto->address);
        self::assertNull($a->crypto->memo);
        self::assertSame('25.104', $a->crypto->amount);
        self::assertSame('25.104', $a->crypto->receivedAmount);
        self::assertNull($a->crypto->transactionHash);
        self::assertFalse($a->crypto->underpaid);

        self::assertNull($a->crypto->amountReceived, 'no value before coins arrive');
        self::assertNull($a->crypto->arrivedAt);

        $short = ['received_amount' => '20', 'transaction_hash' => '0xa1b2c3', 'underpaid' => true, 'amount_received' => 1990,
            'arrived_at' => '2026-11-16T13:05:00Z'] + $sent;
        $partly = Payment::fromArray(Fixture::with('payment_minimal', ['status' => 'partially_paid', 'amount_received' => 1990, 'amount_remaining' => 509,
            'cards' => [['outcome' => 'declined'] + $card], 'attempts' => [['status' => 'declined', 'code' => 'partially_paid', 'crypto' => $short] + $attempt]]));
        self::assertSame(PaymentStatus::PartiallyPaid, $partly->status);
        self::assertNull($partly->failureCode);
        self::assertTrue($partly->attempts[0]->crypto?->underpaid);
        self::assertSame('20', $partly->attempts[0]->crypto->receivedAmount);
        self::assertSame('0xa1b2c3', $partly->attempts[0]->crypto->transactionHash);
        self::assertSame(1990, $partly->attempts[0]->crypto->amountReceived);
        self::assertSame('2026-11-16T13:05:00+00:00', $partly->attempts[0]->crypto->arrivedAt?->format(DATE_ATOM));

        $other = Payment::fromArray(Fixture::json('payment_full'));
        self::assertNull($other->cards[0]->coin, 'a card has no coin');
        self::assertNull($other->attempts[0]->crypto, 'nor a card attempt a transfer');
    }

    /**
     * Stripe's Link: the card saved with it, or a bank account (brand `link`, last4 `0000`).
     */
    #[DataProvider('linkCards')]
    public function testLinkPayment(string $brand, string $last4, CardBrand $want): void
    {
        $card = ['seq' => 1, 'source' => 'link', 'outcome' => 'approved', 'token' => null, 'brand' => $brand, 'bin' => '', 'last4' => $last4,
            'exp_month' => 0, 'exp_year' => 0, 'route_plan' => ['mid_st01'], 'submitted_at' => '2026-12-10T10:00:00Z'];
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['cards' => [$card]]));

        self::assertSame(CardSource::Link, $p->cards[0]->source);
        self::assertSame($want, $p->cards[0]->brand);
        self::assertSame($last4, $p->cards[0]->last4);
    }

    /**
     * @return iterable<string, array{string, string, CardBrand}>
     */
    public static function linkCards(): iterable
    {
        yield 'a card in Link' => ['visa', '4242', CardBrand::Visa];
        yield 'a bank account in Link' => ['link', '0000', CardBrand::Link];
    }

    public function testNextActionUrlOfTheWrongType(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Payment::fromArray(Fixture::with('payment_minimal', ['next_action' => ['type' => 'three_d_secure', 'url' => 7, 'expires_at' => '2026-11-05T10:10:00Z']]));
    }

    public function testDebugOutputRedactsThe3dsUrl(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_card_fields'));

        foreach ([self::dump($p), print_r($p, true), self::dump($p->nextAction)] as $output) {
            self::assertStringNotContainsString('Acs0Session0Mock', $output);
            self::assertStringContainsString('[redacted]', $output);
        }
        self::assertSame('https://acs.example-bank.test/challenge?session=Acs0Session0Mock', $p->nextAction?->url, 'readable in code');
        self::assertNull(Payment::fromArray(Fixture::with('payment_minimal', ['next_action' => ['type' => 'three_d_secure', 'expires_at' => '2026-11-05T10:10:00Z']]))->nextAction?->__debugInfo()['url']);
    }

    public function testIntegerExchangeRateReadsAsFloat(): void
    {
        $p = Payment::fromArray(Fixture::with('payment_minimal', ['exchange_rate' => 1, 'base_amount' => 1500, 'base_currency' => 'USD']));

        self::assertSame(1.0, $p->exchangeRate);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, \Closure(Payment): mixed}>
     */
    public static function unknownEnumValues(): iterable
    {
        yield 'status' => [['status' => 'on_hold'], static fn(Payment $p) => $p->status];
        yield 'capture_mode' => [['capture_mode' => 'delayed'], static fn(Payment $p) => $p->captureMode];
        yield 'type' => [['type' => 'moto'], static fn(Payment $p) => $p->type];
        yield 'mode' => [['mode' => 'hybrid'], static fn(Payment $p) => $p->mode];
        yield 'mit_reason' => [['mit_reason' => 'resubmission'], static fn(Payment $p) => $p->mitReason];
        yield 'card_usage' => [['card_usage' => 'delayed_charge'], static fn(Payment $p) => $p->cardUsage];
        yield 'failure_code' => [['failure_code' => 'new_reason'], static fn(Payment $p) => $p->failureCode];
        yield 'cancellation_reason' => [['cancellation_reason' => 'abandoned'], static fn(Payment $p) => $p->cancellationReason];
    }

    /**
     * @param array<string, mixed>          $override
     * @param \Closure(Payment): mixed      $read
     */
    #[DataProvider('unknownEnumValues')]
    public function testUnknownEnumValueReadsAsUnknown(array $override, \Closure $read): void
    {
        $data = Fixture::with('payment_minimal', $override);
        $p = Payment::fromArray($data);

        $value = $read($p);
        self::assertInstanceOf(\BackedEnum::class, $value);
        self::assertSame('Unknown', $value->name);
        self::assertSame($data, $p->raw, 'the value as sent stays on raw');
    }

    public function testUnknownNestedEnumValuesReadAsUnknown(): void
    {
        $data = Fixture::json('payment_full');
        $data = Fixture::set($data, 'cards.0.brand', 'rupay');
        $data = Fixture::set($data, 'cards.0.source', 'cash_app');
        $data = Fixture::set($data, 'attempts.0.connector', 'worldpay');
        $data = Fixture::set($data, 'attempts.0.status', 'timed_out');
        $data = Fixture::set($data, 'skipped_mids.0.reason', 'maintenance');
        $data = Fixture::set($data, 'pending_operation.type', 'reauthorize');
        $data = Fixture::set($data, 'last_operation_error.type', 'increment');

        $p = Payment::fromArray($data);

        self::assertSame(OperationType::Unknown, $p->pendingOperation?->type);
        self::assertSame(OperationType::Unknown, $p->lastOperationError?->type);
        self::assertSame(CardBrand::Unknown, $p->cards[0]->brand);
        self::assertSame(CardSource::Unknown, $p->cards[0]->source);
        self::assertSame(Connector::Unknown, $p->attempts[0]->connector);
        self::assertSame(AttemptStatus::Unknown, $p->attempts[0]->status);
        self::assertSame(SkipReason::Unknown, $p->skippedMids[0]->reason);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPayments(): iterable
    {
        foreach (['id', 'status', 'amount', 'currency', 'capture_mode', 'type', 'max_cards', 'cards', 'attempts', 'amount_captured', 'amount_refunded', 'created_at', 'livemode'] as $required) {
            yield 'missing ' . $required => [Fixture::with('payment_minimal', [], [$required]), $required, 'is missing'];
        }
        $full = Fixture::json('payment_full');

        yield 'null id' => [self::minimalWith(['id' => null]), 'id', 'is missing'];
        yield 'int id' => [self::minimalWith(['id' => 42]), 'id', 'must be a string, got int'];
        yield 'string amount' => [self::minimalWith(['amount' => '4999']), 'amount', 'must be an integer, got string'];
        yield 'float amount' => [self::minimalWith(['amount' => 49.99]), 'amount', 'must be an integer, got float'];
        yield 'string livemode' => [self::minimalWith(['livemode' => 'false']), 'livemode', 'must be a boolean, got string'];
        yield 'enum as int' => [self::minimalWith(['status' => 1]), 'status', 'must be a string, got int'];
        yield 'bad date' => [self::minimalWith(['created_at' => 'yesterday']), 'created_at', 'must be an RFC 3339 date-time, got "yesterday"'];
        yield 'date without zone' => [self::minimalWith(['created_at' => '2026-10-11T09:30:00']), 'created_at', 'must be an RFC 3339 date-time, got "2026-10-11T09:30:00"'];
        yield 'cards not a list' => [self::minimalWith(['cards' => ['a' => 1]]), 'cards', 'must be a list, got object'];
        yield 'card not an object' => [self::minimalWith(['cards' => ['x']]), 'cards[0]', 'must be an object, got string'];
        yield 'checkout not an object' => [self::minimalWith(['checkout' => 'x']), 'checkout', 'must be an object, got string'];
        yield 'metadata a list' => [self::minimalWith(['metadata' => ['a', 'b']]), 'metadata', 'must be an object, got list'];
        yield 'metadata value not a string' => [self::minimalWith(['metadata' => ['n' => 1]]), 'metadata.n', 'must be a string, got int'];
        yield 'exchange rate a string' => [self::minimalWith(['exchange_rate' => '0.9']), 'exchange_rate', 'must be a number, got string'];
        yield 'nested checkout field' => [self::minimalWith(['checkout' => ['return_url' => 'https://shop.example.com/return']]), 'checkout.expires_at', 'is missing'];
        yield 'checkout return_url as int' => [self::minimalWith(['checkout' => ['expires_at' => '2026-10-11T10:00:00Z', 'return_url' => 1]]), 'checkout.return_url', 'must be a string, got int'];
        yield 'mode as int' => [self::minimalWith(['mode' => 1]), 'mode', 'must be a string, got int'];
        yield 'payment_link as int' => [self::minimalWith(['payment_link' => 7]), 'payment_link', 'must be a string, got int'];
        yield 'deeply nested decline field' => [
            Fixture::set($full, 'cards.0.decline.category', 7),
            'cards[0].decline.category',
            'must be a string, got int',
        ];
        yield 'route plan entry' => [Fixture::set($full, 'cards.1.route_plan.1', null), 'cards[1].route_plan[1]', 'must be a string, got null'];
        yield 'bad capture_before' => [self::minimalWith(['capture_before' => 'soon']), 'capture_before', 'must be an RFC 3339 date-time, got "soon"'];
        yield 'pending operation not an object' => [self::minimalWith(['pending_operation' => 'capture']), 'pending_operation', 'must be an object, got string'];
        yield 'pending operation without requested_at' => [Fixture::set($full, 'pending_operation.requested_at', null), 'pending_operation.requested_at', 'is missing'];
        yield 'pending operation amount a string' => [Fixture::set($full, 'pending_operation.amount', '2500'), 'pending_operation.amount', 'must be an integer, got string'];
        yield 'operation error without code' => [Fixture::set($full, 'last_operation_error.code', null), 'last_operation_error.code', 'is missing'];
        yield 'operation error without created_at' => [Fixture::set($full, 'last_operation_error.created_at', null), 'last_operation_error.created_at', 'is missing'];
        yield 'attempt authentication' => [
            Fixture::set($full, 'attempts.2.authentication', ['flow' => 'challenge']),
            'attempts[2].authentication.result',
            'is missing',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidPayments')]
    public function testInvalidPaymentNamesTheField(array $data, string $field, string $problem): void
    {
        try {
            Payment::fromArray($data);
            self::fail('Expected an UnexpectedValueException.');
        } catch (UnexpectedValueException $e) {
            self::assertSame($field, $e->field);
            self::assertSame($problem, $e->problem);
            self::assertStringContainsString('`' . $field . '`', $e->getMessage());
        }
    }

    public function testDebugOutputRedactsTheClientSecret(): void
    {
        $p = Payment::fromArray(Fixture::json('payment_created'));

        foreach ([self::dump($p), print_r($p, true)] as $output) {
            self::assertStringNotContainsString('pcs_SuperSecretClientSecret123', $output);
            self::assertStringContainsString('[redacted]', $output);
            self::assertStringContainsString('pay_Cr3atedHosted0001', $output);
        }
        self::assertStringNotContainsString('pcs_SuperSecretClientSecret123', self::dump($p->checkout));

        // The real values stay readable in code.
        self::assertSame('pcs_SuperSecretClientSecret123', $p->clientSecret);
    }

    public function testDebugOutputWithoutASecretKeepsNulls(): void
    {
        $info = Payment::fromArray(Fixture::json('payment_minimal'))->__debugInfo();

        self::assertNull($info['clientSecret']);
        self::assertSame('pay_Min1mal000000000', $info['id']);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function minimalWith(array $overrides): array
    {
        return Fixture::with('payment_minimal', $overrides);
    }

    private static function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }
}

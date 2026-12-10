<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * How a card entered a payment.
 */
enum CardSource: string implements ApiEnum
{
    use UnknownFallback;

    /** Typed on the hosted checkout page, or in the card fields (`card_token: "otok_…"`). */
    case Entered = 'entered';
    /** A customer's saved card: picked on the checkout page, or sent as `card_token` on create. */
    case SavedCard = 'saved_card';
    case ApplePay = 'apple_pay';
    case GooglePay = 'google_pay';
    /** Stripe's Link, on a Lite payment's page: the card or bank account the customer saved with Link. */
    case Link = 'link';
    /** Ways to pay besides a card, picked on the hosted checkout page or sent as `payment_method` on create. */
    case PayPal = 'paypal';
    case Klarna = 'klarna';
    case Afterpay = 'afterpay';
    case Affirm = 'affirm';
    case AmazonPay = 'amazon_pay';
    case CashApp = 'cashapp';
    case Ideal = 'ideal';
    case Bancontact = 'bancontact';
    case P24 = 'p24';
    case Trustly = 'trustly';
    case Multibanco = 'multibanco';
    case KakaoPay = 'kakao_pay';
    /** A crypto transfer: the coin is the card's `coin`, the transfer the attempt's `crypto`. */
    case Crypto = 'crypto';
    /** A value this SDK version doesn't know. */
    case Unknown = 'unknown';
}

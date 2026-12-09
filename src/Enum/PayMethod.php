<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * What a hosted payment's page takes, chosen for the customer (`payment_method` on create): a card only, or a way to pay
 * besides a card, which the page starts at once.
 */
enum PayMethod: string implements ApiEnum
{
    use UnknownFallback;

    /** The card form only, on every try: no other way to pay is listed. Saved cards and wallets are cards. */
    case Card = 'card';
    /** PayPal's own page, where the customer logs in to PayPal or pays by card as PayPal's guest. */
    case PayPal = 'paypal';
    case Klarna = 'klarna';
    /** Afterpay, called Clearpay in the UK. */
    case Afterpay = 'afterpay';
    case Affirm = 'affirm';
    case AmazonPay = 'amazon_pay';
    /** Cash App Pay: on Stripe the customer scans a code on the payment page, or opens the app on a phone. */
    case CashApp = 'cashapp';
    case Ideal = 'ideal';
    case Bancontact = 'bancontact';
    case P24 = 'p24';
    case Trustly = 'trustly';
    /** Multibanco (Portugal): on Stripe the customer gets a voucher to pay at a cash machine or in their bank's app (`nextAction->voucher`). */
    case Multibanco = 'multibanco';
    case KakaoPay = 'kakao_pay';
    /** A crypto transfer: the customer picks the coin and its network on the payment page, and sends it from there (`nextAction->crypto`). */
    case Crypto = 'crypto';
    /** A value this SDK version doesn't know. */
    case Unknown = 'unknown';
}

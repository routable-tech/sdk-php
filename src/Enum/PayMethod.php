<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * A way to pay besides a card: `payment_method` on create, which the payment page starts at once.
 */
enum PayMethod: string implements ApiEnum
{
    use UnknownFallback;

    /** PayPal's own page, where the customer logs in to PayPal or pays by card as PayPal's guest. */
    case PayPal = 'paypal';
    case Klarna = 'klarna';
    case Ideal = 'ideal';
    case Bancontact = 'bancontact';
    case P24 = 'p24';
    case Trustly = 'trustly';
    /** A value this SDK version doesn't know. */
    case Unknown = 'unknown';
}

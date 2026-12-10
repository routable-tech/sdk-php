<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * A card's network.
 */
enum CardBrand: string implements ApiEnum
{
    use UnknownFallback;

    case Visa = 'visa';
    case Mastercard = 'mastercard';
    case Amex = 'amex';
    case Discover = 'discover';
    case Jcb = 'jcb';
    case Diners = 'diners';
    case Unionpay = 'unionpay';
    /** A payment made from a bank account in Stripe's Link (its last4 is `0000`). Only ever on a Lite payment's card. */
    case Link = 'link';
    /** The API couldn't tell, or a brand this SDK version doesn't know. */
    case Unknown = 'unknown';
}

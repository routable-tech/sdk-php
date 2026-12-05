<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * Why a MID in the routing profile wasn't tried for a payment.
 */
enum SkipReason: string implements ApiEnum
{
    use UnknownFallback;

    case UnsupportedCurrency = 'unsupported_currency';
    case UnsupportedBrand = 'unsupported_brand';
    case UnsupportedPaymentType = 'unsupported_payment_type';
    case Disabled = 'disabled';
    case CredentialsMissing = 'credentials_missing';
    /** The MID's circuit breaker is open after repeated errors. */
    case CircuitOpen = 'circuit_open';
    case CapReached = 'cap_reached';
    case AlreadyAttempted = 'already_attempted';
    /** The card was already tried at this MID's acquirer, and the cascade skips the same acquirer. */
    case SameAcquirer = 'same_acquirer';
    /** Lite: the MID's own checkout domain isn't ready. */
    case DomainNotReady = 'domain_not_ready';
    /** Lite: the MID's gateway can't take payments on the payment page. */
    case CheckoutUnsupported = 'checkout_unsupported';
    /** A value this SDK version doesn't know. */
    case Unknown = 'unknown';
}

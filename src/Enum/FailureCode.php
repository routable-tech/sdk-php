<?php

declare(strict_types=1);

namespace Routable\Enum;

/**
 * Why a payment `failed`.
 */
enum FailureCode: string implements ApiEnum
{
    use UnknownFallback;

    /** Every eligible MID was tried and declined. */
    case CascadeExhausted = 'cascade_exhausted';
    /** The cascade ran out of its time budget. */
    case CascadeTimeout = 'cascade_timeout';
    /** Lost, stolen, expired card or wrong CVC: never retried on another MID. */
    case HardDecline = 'hard_decline';
    /** The issuer's merchant advice says never retry this card. */
    case DoNotRetry = 'do_not_retry';
    case Fraud = 'fraud';
    /** The bank wants 3-D Secure, which a card-token payment can't run: use a hosted payment. */
    case AuthenticationRequired = 'authentication_required';
    /** 3-D Secure didn't verify the customer. */
    case AuthenticationFailed = 'authentication_failed';
    /** The last try was a payment method the customer left part-way. */
    case Abandoned = 'abandoned';
    /** No MID in the routing profile could take the payment (currency, brand, disabled…). */
    case NoEligibleMid = 'no_eligible_mid';
    /** Approved, but every try to capture it was refused: the hold was cancelled and nothing charged (`lastOperationError`). */
    case CaptureFailed = 'capture_failed';
    /**
     * A crypto transfer brought less than due: a partial order. The customer was told to contact you, and the attempt's
     * `crypto` says what arrived. Refund or complete it in your crypto gateway's account.
     */
    case Underpaid = 'underpaid';
    /** A value this SDK version doesn't know. */
    case Unknown = 'unknown';
}

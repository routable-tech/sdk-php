<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Enum\PayMethod;
use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * A voucher the customer pays later (`nextAction->type` `voucher`: Multibanco on Stripe), at a cash machine or in
 * their bank's app: what to pay, to whom and by when. None of it is secret; it only lets someone pay you. The payment
 * page shows it; you may show it too.
 */
final class Voucher
{
    /**
     * @param PayMethod            $paymentMethod The voucher's method.
     * @param string|null          $entity        The entity paid to (Multibanco's); null for a method without one.
     * @param string               $reference     The reference paid to.
     * @param int                  $amount        The amount to pay, in the currency's minor units.
     * @param string               $currency      Three-letter ISO code, upper case.
     * @param \DateTimeImmutable   $expiresAt     When it can no longer be paid.
     * @param string|null          $url           Its printable copy, by Routable's link on your payment page's domain
     *                                            (Lite) or Routable's (Pro); null when there's none.
     * @param array<string, mixed> $raw           The object as the API sent it.
     */
    public function __construct(
        public readonly PayMethod $paymentMethod,
        public readonly ?string $entity,
        public readonly string $reference,
        public readonly int $amount,
        public readonly string $currency,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?string $url,
        public readonly array $raw,
    ) {}

    /**
     * @internal
     *
     * @param array<string, mixed> $data
     *
     * @throws UnexpectedValueException
     */
    public static function fromArray(array $data): self
    {
        return new self(
            paymentMethod: Data::enum($data, 'payment_method', PayMethod::class),
            entity: Data::nullableString($data, 'entity'),
            reference: Data::string($data, 'reference'),
            amount: Data::int($data, 'amount'),
            currency: Data::string($data, 'currency'),
            expiresAt: Data::dateTime($data, 'expires_at'),
            url: Data::nullableString($data, 'url'),
            raw: $data,
        );
    }
}

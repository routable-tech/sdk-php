<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * Who paid, as the hosted payment page collected it when the first card was confirmed, or as sent on create with
 * `customer.create: false`. Set for guests and for payments with a customer alike.
 */
final class CustomerDetails
{
    /**
     * @param string|null          $email The payer's email; null only for details sent with `customer.create: false`
     *                                    without one, before the page's confirm.
     * @param string|null          $name  The name on the card; null when none was given.
     * @param array<string, mixed> $raw   The object as the API sent it.
     * @param string|null          $phone The phone sent with `customer.create: false`; null for none.
     */
    public function __construct(
        public readonly ?string $email,
        public readonly ?string $name,
        public readonly array $raw,
        public readonly ?string $phone = null,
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
            email: Data::nullableString($data, 'email'),
            name: Data::nullableString($data, 'name'),
            raw: $data,
            phone: Data::nullableString($data, 'phone'),
        );
    }
}

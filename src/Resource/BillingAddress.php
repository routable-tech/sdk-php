<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * The billing address a payment was made with (`billing_address` on create), as sent: a field that wasn't is null.
 */
final class BillingAddress
{
    /**
     * @param string|null          $line1      Street and number.
     * @param string|null          $line2      Apartment, suite or floor.
     * @param string|null          $city       The city.
     * @param string|null          $region     The state, province or county.
     * @param string|null          $postalCode The postal code.
     * @param string               $country    ISO 3166-1 alpha-2, upper case.
     * @param array<string, mixed> $raw        The object as the API sent it.
     */
    public function __construct(
        public readonly ?string $line1,
        public readonly ?string $line2,
        public readonly ?string $city,
        public readonly ?string $region,
        public readonly ?string $postalCode,
        public readonly string $country,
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
            line1: Data::nullableString($data, 'line1'),
            line2: Data::nullableString($data, 'line2'),
            city: Data::nullableString($data, 'city'),
            region: Data::nullableString($data, 'region'),
            postalCode: Data::nullableString($data, 'postal_code'),
            country: Data::string($data, 'country'),
            raw: $data,
        );
    }
}

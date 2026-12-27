<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Enum\CardBrand;
use Routable\Enum\CardSource;
use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * What a {@see PaymentLinkPayment} was paid with: a card's network and last 4 digits, and how it was paid. For a way to
 * pay besides a card (`CardSource::Ideal`), `brand` is `Unknown` and `last4` is empty.
 */
final class PaymentLinkCard
{
    /**
     * @param CardBrand            $brand  The card's network.
     * @param string               $last4  Last 4 digits.
     * @param array<string, mixed> $raw    The object as the API sent it.
     * @param CardSource|null      $source How it was paid, a card's or another way to pay; null from an API before
     *                                     the field.
     */
    public function __construct(
        public readonly CardBrand $brand,
        public readonly string $last4,
        public readonly array $raw,
        public readonly ?CardSource $source = null,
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
            brand: Data::enum($data, 'brand', CardBrand::class),
            last4: Data::string($data, 'last4'),
            raw: $data,
            source: Data::nullableEnum($data, 'source', CardSource::class),
        );
    }
}

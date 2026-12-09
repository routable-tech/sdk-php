<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * A crypto transfer the customer sends from the payment page (`nextAction->type` `crypto`): the coin, the address with
 * its memo when the coin needs one, and the exact amount, quoted at a fixed rate until `expiresAt`. None of it is
 * secret; it only lets someone pay you. The payment page shows it; there's nothing for you to do.
 *
 * Once coins are seen on their way the payment is `processing` while they're confirmed, with no next action: the
 * attempt's `crypto` says what arrived.
 */
final class CryptoTransfer
{
    /**
     * @param string               $coin           The coin on its network, as the gateway names it (`btc`, `usdttrc20`).
     * @param string|null          $network        The network, when the gateway names it (`trx`).
     * @param string               $address        Where to send it.
     * @param string|null          $memo           The memo or destination tag the transfer must carry (XRP, XLM and
     *                                             others); null for a coin without one.
     * @param string               $amount         The exact amount to send, in the coin, as a decimal string (`"25.104"`).
     * @param int                  $priceAmount    What it pays, in the payment's currency's minor units.
     * @param string               $priceCurrency  The payment's currency.
     * @param \DateTimeImmutable   $expiresAt      When the quote ends. A transfer on its way by then still counts.
     * @param string|null          $receivedAmount What the gateway has seen arrive so far, in the coin; null for nothing.
     * @param array<string, mixed> $raw            The object as the API sent it.
     */
    public function __construct(
        public readonly string $coin,
        public readonly ?string $network,
        public readonly string $address,
        public readonly ?string $memo,
        public readonly string $amount,
        public readonly int $priceAmount,
        public readonly string $priceCurrency,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?string $receivedAmount,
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
            coin: Data::string($data, 'coin'),
            network: Data::nullableString($data, 'network'),
            address: Data::string($data, 'address'),
            memo: Data::nullableString($data, 'memo'),
            amount: Data::string($data, 'amount'),
            priceAmount: Data::int($data, 'price_amount'),
            priceCurrency: Data::string($data, 'price_currency'),
            expiresAt: Data::dateTime($data, 'expires_at'),
            receivedAmount: Data::nullableString($data, 'received_amount'),
            raw: $data,
        );
    }
}

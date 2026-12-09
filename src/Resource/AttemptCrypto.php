<?php

declare(strict_types=1);

namespace Routable\Resource;

use Routable\Exception\UnexpectedValueException;
use Routable\Internal\Data;

/**
 * A crypto attempt's transfer (`attempt->crypto`): what the customer was asked to send and where, and what arrived.
 * Amounts are decimal strings in the coin, never floats.
 */
final class AttemptCrypto
{
    /**
     * @param string               $coin            The coin on its network, as the gateway names it (`usdttrc20`).
     * @param string|null          $network         The network, when the gateway names it.
     * @param string               $address         Where it was to be sent.
     * @param string|null          $memo            The memo or destination tag it had to carry; null for none.
     * @param string               $amount          The amount asked for, in the coin.
     * @param string|null          $receivedAmount  What arrived, in the coin; null for nothing.
     * @param string|null          $transactionHash The transaction's hash, when the gateway gave it.
     * @param bool                 $underpaid       Less than due arrived: the payment failed as `underpaid`.
     * @param array<string, mixed> $raw             The object as the API sent it.
     */
    public function __construct(
        public readonly string $coin,
        public readonly ?string $network,
        public readonly string $address,
        public readonly ?string $memo,
        public readonly string $amount,
        public readonly ?string $receivedAmount,
        public readonly ?string $transactionHash,
        public readonly bool $underpaid,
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
            receivedAmount: Data::nullableString($data, 'received_amount'),
            transactionHash: Data::nullableString($data, 'transaction_hash'),
            underpaid: Data::bool($data, 'underpaid'),
            raw: $data,
        );
    }
}

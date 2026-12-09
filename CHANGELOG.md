### Added

- `PayMethod` and `CardSource`: `Crypto`; `Connector`: `NowPayments`; `FailureCode`: `Underpaid`. Earlier versions read
  them as `Unknown`.
- `NextAction::$crypto` (`CryptoTransfer`): while a payment's `nextAction->type` is `crypto`, the coin, network,
  address, memo and exact amount the customer sends from the payment page, the price it pays, when the quote ends and
  what has arrived so far.
- `Attempt::$crypto` (`AttemptCrypto`): a crypto attempt's transfer, what was asked and where, what arrived, the
  transaction hash and whether it was underpaid. `PaymentCard::$coin`: the coin a crypto customer picked.
- `payments->create()`'s `payment_method` type accepts `crypto`.
- `Payment::$amountReceived`: what the payment has received, in minor units. The amount captured, or for crypto the
  gateway's own value of what arrived (more than `amount` when overpaid, less when underpaid); null when coins arrived
  that the gateway gave no value for, or from an API before the field.
- `LatePayment::$amountReceived`: what a payment that arrived after its attempt closed is worth; null when unknown.

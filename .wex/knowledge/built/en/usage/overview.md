## Configuration

```yaml
wexample_symfony_remote_market_broker_hyperliquid:
    address: '%env(HYPERLIQUID_ADDRESS)%'
    url: 'https://api.hyperliquid.xyz'   # the default
```

The address defaults to the `HYPERLIQUID_ADDRESS` environment variable. Empty, the broker's status reads Unconfigured and every reading of the account throws `BrokerNotConfiguredException`, a `BrokerException`.

`options` takes php-api's `ClientOptions`, as every remote of symfony-remote does (`timeout`, in seconds). Every question is a POST to `/info`: none is ever tried again, whatever `retries` says.

## What it reads

`HyperliquidBroker` (named `hyperliquid`) reads the public `/info` endpoint:

- `readBalance()`: Hyperliquid's own account value, in USDC — the one its portfolio page shows: spot balances and every perp exchange together, a unified account counted once. It is the last point of the `portfolio` answer's day.
- `readBalanceHistory($from)`: the same value over time, as Hyperliquid keeps it — every few minutes over the last day, sparser over the week, the month and since the account began —, the periods joined once per moment.
- `readPositions()`: the main perp exchange and every builder's (HIP-3, `xyz:GOLD`), the side from the size's sign, in USDC.
- `readFills($from, $to)`: `userFillsByTime`, page after page of 2 000, each fill once — by its `tid` —, oldest first. The fee is Hyperliquid's: negative for a rebate already.
- `readStockExchange($symbol)`: where the share a market follows is quoted, read in what its builder wrote of it (`perpAnnotation`): the first exchange named before a code, `(KRX: 000660)`. An index names none; a name not known here is a `BrokerException`. Public, one market an answer: a request each on the limit the address shares with whatever trades from it — ask for a few at a time.

`checkStatus()` asks Hyperliquid whether it knows an account at the address.

## Fees, prices, paper

- `readFees($kind)`: the account's own tier (`userFees`), on perpetuals and on spot, in USDC. A builder's exchange may add its own fee on top, which this does not read.
- `readPrice($symbol)`: the middle of the book (`allMids`), on the exchange the symbol names — `BTC` on the main one, `xyz:GOLD` on `xyz`.

Both readable, the account has its paper twin `hyperliquid_paper` (`PaperBrokerFactory`).

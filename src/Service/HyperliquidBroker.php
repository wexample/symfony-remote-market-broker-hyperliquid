<?php

namespace Wexample\SymfonyRemoteMarketBrokerHyperliquid\Service;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Interface\RemoteInterface;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountFill;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountPosition;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountTransfer;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerCapabilities;
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Class\ListedMarket;
use Wexample\SymfonyRemoteMarketBroker\Class\MarketCandle;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarginMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\OrderType;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionMode;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\BalanceHistoryReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CandleReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\CapabilityReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\MarketListReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\TransferReaderInterface;

/**
 * A Hyperliquid account, read by its address on the public `/info` endpoint:
 * no key is needed to read an account, only to trade it.
 *
 * Its worth is Hyperliquid's own account value, in USDC — the one its
 * portfolio page shows, spot balances and every perp exchange's positions
 * together, a unified account counted once —, and Hyperliquid keeps it over
 * time: a point every few minutes over the last day, sparser further back.
 * Its positions are read on the main perp exchange and on every builder's
 * (HIP-3: `xyz:GOLD`, `xyz:ANT`…).
 *
 * Its fees are the account's own tier (`userFees`), on perpetuals and on spot;
 * a builder's exchange may add its own on top, which this does not read. A
 * price is the middle of the book (`allMids`), on the exchange the symbol names.
 *
 * Its markets are its perpetuals, on the main exchange and every builder's,
 * and its spot pairs, public (`meta`, `spotMeta`): an order is worth
 * `MIN_NOTIONAL` at least, its size in steps of `szDecimals`.
 *
 * Its candles are public too (`candleSnapshot`), a builder's market asked by
 * its prefixed name (`xyz:GOLD`): Hyperliquid keeps about the last 5000 bars
 * of each width, a minute's going back some three days and an hour's some
 * seven months — older is gone.
 *
 * Its transfers are read on its ledger (`userNonFundingLedgerUpdates`): the
 * bridge's deposits and withdrawals, and what it sent to or received from
 * another address — a sub-account among them, worth apart from its master.
 */
class HyperliquidBroker implements CapabilityReaderInterface, AccountBalanceReaderInterface, BalanceHistoryReaderInterface, PositionReaderInterface, FillReaderInterface, FeeReaderInterface, PriceReaderInterface, MarketListReaderInterface, TransferReaderInterface, CandleReaderInterface, RemoteInterface
{
    public const string DEFAULT_URL = 'https://api.hyperliquid.xyz';

    /** The smallest order Hyperliquid takes, in USDC, on every market. */
    private const string MIN_NOTIONAL = '10';

    /** The fills one answer holds at most: a full one asks for the next. */
    private const int FILLS_PAGE = 2000;

    /** The ledger entries one answer holds at most: a full one asks for the next. */
    private const int LEDGER_PAGE = 500;

    /** The bars one answer holds at most, the window's latest: a full one asks for the older ones. */
    private const int CANDLES_PAGE = 5000;

    /** Hyperliquid's interval for each bar width, in seconds. */
    private const array INTERVALS = [
        60 => '1m',
        300 => '5m',
        900 => '15m',
        3600 => '1h',
        14400 => '4h',
        86400 => '1d',
        604800 => '1w',
    ];

    /** Hyperliquid's portfolio periods, coarsest first: the finer ones say the recent days more closely. */
    private const array PERIODS = ['allTime', 'month', 'week', 'day'];

    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?string $address = null,
    ) {
    }

    public function getName(): string
    {
        return 'hyperliquid';
    }

    public function getKey(): string
    {
        return 'market_broker_hyperliquid';
    }

    public function getLabel(): string
    {
        return 'Hyperliquid account';
    }

    /**
     * Perpetuals sold short as easily as bought, one net position a market
     * (no hedging), up to 50× on its main exchange — its markets allow less,
     * the builders' (`xyz`) often isolated margin alone.
     */
    public function readCapabilities(): BrokerCapabilities
    {
        return new BrokerCapabilities(
            canShort: true,
            positionModes: [PositionMode::Net],
            maxLeverage: 50,
            marginModes: [MarginMode::Cross, MarginMode::Isolated],
            orderTypes: [OrderType::Market, OrderType::Limit, OrderType::StopMarket, OrderType::StopLimit],
        );
    }

    public function checkStatus(): RemoteStatus
    {
        if (! $this->isConfigured()) {
            return RemoteStatus::unconfigured('No Hyperliquid address.');
        }
        $role = $this->info(['type' => 'userRole', 'user' => $this->address])['role'] ?? 'missing';

        return 'missing' === $role ? RemoteStatus::down('Hyperliquid knows no account at this address.') : RemoteStatus::up();
    }

    public function readBalance(): AccountBalance
    {
        $points = $this->historyOf($this->info(['type' => 'portfolio', 'user' => $this->address]), ['day']);

        return end($points) ?: throw new BrokerException('Hyperliquid answered no account value.');
    }

    public function readBalanceHistory(DateTimeInterface $from): iterable
    {
        $points = $this->historyOf($this->info(['type' => 'portfolio', 'user' => $this->address]), self::PERIODS);

        return array_values(array_filter($points, static fn (AccountBalance $point): bool => $point->readAt >= $from));
    }

    public function readPositions(): iterable
    {
        // The main perp exchange is named by nothing; the builders' by their name.
        $exchanges = [null, ...array_column(array_filter($this->info(['type' => 'perpDexs'])), 'name')];
        $positions = [];
        foreach ($exchanges as $exchange) {
            $state = $this->info(array_filter(['type' => 'clearinghouseState', 'user' => $this->address, 'dex' => $exchange]));
            foreach ($state['assetPositions'] ?? [] as $asset) {
                $position = $asset['position'];
                $size = (string) $position['szi'];
                if (0 === preg_match('/[1-9]/', $size)) {
                    continue;
                }
                $positions[] = new AccountPosition(
                    $position['coin'],
                    str_starts_with($size, '-') ? PositionSide::Short : PositionSide::Long,
                    ltrim($size, '-'),
                    'USDC',
                    self::decimal($position['entryPx'] ?? null),
                    self::markOf($position),
                    self::decimal($position['unrealizedPnl'] ?? null),
                    isset($position['leverage']['value']) ? (float) $position['leverage']['value'] : null,
                    $position + ['dex' => $exchange],
                );
            }
        }

        return $positions;
    }

    public function readFees(MarketKind $kind): BrokerFees
    {
        $fees = $this->info(['type' => 'userFees', 'user' => $this->address]);

        return match ($kind) {
            MarketKind::Perpetual => new BrokerFees((float) $fees['userAddRate'], (float) $fees['userCrossRate'], 'USDC'),
            MarketKind::Spot => new BrokerFees((float) $fees['userSpotAddRate'], (float) $fees['userSpotCrossRate'], 'USDC'),
            default => throw new BrokerException(sprintf('Hyperliquid trades perpetuals and spot, not %s markets.', $kind->value)),
        };
    }

    public function readPrice(string $symbol): string
    {
        // `xyz:GOLD` is on the builder exchange `xyz`; `BTC` on the main one.
        $exchange = str_contains($symbol, ':') ? strstr($symbol, ':', true) : null;
        $mids = $this->info(array_filter(['type' => 'allMids', 'dex' => $exchange]));

        return isset($mids[$symbol]) ? (string) $mids[$symbol] : throw new BrokerException(sprintf('Hyperliquid has no market %s.', $symbol));
    }

    public function readMarkets(): array
    {
        $markets = [];
        $exchanges = [null, ...array_column(array_filter($this->info(['type' => 'perpDexs'], true)), 'name')];
        foreach ($exchanges as $exchange) {
            foreach ($this->info(array_filter(['type' => 'meta', 'dex' => $exchange]), true)['universe'] ?? [] as $perpetual) {
                if ($perpetual['isDelisted'] ?? false) {
                    continue;
                }
                // A builder's names its markets after itself already: `xyz:GOLD`.
                $markets[] = new ListedMarket(
                    $perpetual['name'],
                    str_contains($perpetual['name'], ':') ? substr(strstr($perpetual['name'], ':'), 1) : $perpetual['name'],
                    'USDC',
                    MarketKind::Perpetual,
                    self::MIN_NOTIONAL,
                    null,
                    self::stepOf((int) $perpetual['szDecimals']),
                    null,
                    isset($perpetual['maxLeverage']) ? (float) $perpetual['maxLeverage'] : null,
                    $perpetual + ['dex' => $exchange],
                );
            }
        }
        $spot = $this->info(['type' => 'spotMeta'], true);
        $tokens = array_column($spot['tokens'] ?? [], null, 'index');
        foreach ($spot['universe'] ?? [] as $pair) {
            [$base, $quote] = [$tokens[$pair['tokens'][0]] ?? null, $tokens[$pair['tokens'][1]] ?? null];
            if (null === $base || null === $quote) {
                continue;
            }
            $markets[] = new ListedMarket($pair['name'], $base['name'], $quote['name'], MarketKind::Spot, self::MIN_NOTIONAL, null, self::stepOf((int) $base['szDecimals']), data: $pair);
        }

        return $markets;
    }

    /**
     * Read `CANDLES_PAGE` bars an answer, the window's latest: a full one asks
     * for the older ones before its first, until an answer is short — the end
     * of what Hyperliquid still keeps, a little past its 5000 bars. It gives
     * the bar `from` falls in too, opened before: left out.
     */
    public function readCandles(
        string $symbol,
        int $seconds,
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): array {
        $interval = self::INTERVALS[$seconds] ?? throw new BrokerException(sprintf('Hyperliquid has no bars %d seconds wide.', $seconds));
        $start = (int) $from->format('Uv');
        $end = null === $to ? null : (int) $to->format('Uv');
        $candles = [];
        do {
            $page = $this->info(['type' => 'candleSnapshot', 'req' => array_filter(
                ['coin' => $symbol, 'interval' => $interval, 'startTime' => $start, 'endTime' => $end],
                static fn (mixed $value): bool => null !== $value,
            )], true);
            $known = count($candles);
            foreach ($page as $bar) {
                if ((int) $bar['t'] >= $start) {
                    $candles[(int) $bar['t']] = new MarketCandle(self::dateOf($bar['t']), $seconds, (string) $bar['o'], (string) $bar['h'], (string) $bar['l'], (string) $bar['c'], self::decimal($bar['v'] ?? null), $bar);
                }
            }
            $end = [] === $page ? $start : (int) min(array_column($page, 't')) - 1;
            // An answer giving nothing new would be asked for again and again.
        } while (self::CANDLES_PAGE <= count($page) && $end >= $start && count($candles) > $known);
        ksort($candles);

        return array_values($candles);
    }

    /** The step a size moves by, `decimals` after the point. */
    private static function stepOf(int $decimals): string
    {
        return 0 >= $decimals ? '1' : '0.'.str_repeat('0', $decimals - 1).'1';
    }

    public function readFills(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $fills = [];
        $start = (int) $from->format('Uv');
        do {
            $page = $this->info(array_filter([
                'type' => 'userFillsByTime',
                'user' => $this->address,
                'startTime' => $start,
                'endTime' => null === $to ? null : (int) $to->format('Uv'),
            ]));
            foreach ($page as $fill) {
                // A page starting on the last one's millisecond may give a fill again.
                $fills[(string) $fill['tid']] = self::fillOf($fill);
                $start = max($start, (int) $fill['time'] + 1);
            }
        } while (self::FILLS_PAGE === count($page));
        $fills = array_values($fills);
        usort($fills, static fn (AccountFill $first, AccountFill $second): int => $first->dateExecuted <=> $second->dateExecuted);

        return $fills;
    }

    /**
     * Read on the account's ledger, `LEDGER_PAGE` entries an answer: a full
     * one asks for the next from its last millisecond on, that millisecond
     * included — what it gives again is known by its id.
     *
     * What crosses the account's edge:
     * - a bridge `deposit`, in, and `withdraw`, out, in USDC, Hyperliquid's
     *   hash as `txId`; a withdrawal's fee is said apart from what left;
     * - a USDC `internalTransfer` or `subAccountTransfer`, a token's
     *   `spotTransfer` or `send`, from this address to another — out, with
     *   its fee when paid in the token sent — or from another to this one —
     *   in, nothing kept on it —, the other address as `address`. A
     *   sub-account is an account of its own, worth apart from its master's;
     *   a token's system address (`0x20…`, `0x2222…`) is its way to HyperEVM,
     *   out of what HyperCore counts. A `send` from an address to itself moves
     *   between its own perp exchanges and spot: none.
     *
     * None either, what stays the owner's: spot to perps
     * (`accountClassTransfer`), collateral for a builder's exchange
     * (`activateDexAbstraction`), lending (`borrowLend`), staking
     * (`cStakingTransfer`), a vault's share (`vaultCreate`, `vaultDeposit`,
     * `vaultWithdraw`, `vaultDistribution`) — money still owned, neither
     * brought nor taken away —; nor what was made or lost there:
     * `liquidation`, `rewardsClaim`, `vaultLeaderCommission`, `spotGenesis`,
     * `deployGasAuction`; nor a kind Hyperliquid adds later.
     */
    public function readTransfers(
        DateTimeInterface $from,
        ?DateTimeInterface $to = null
    ): iterable {
        $transfers = [];
        $start = (int) $from->format('Uv');
        do {
            $page = $this->info(array_filter([
                'type' => 'userNonFundingLedgerUpdates',
                'user' => $this->address,
                'startTime' => $start,
                'endTime' => null === $to ? null : (int) $to->format('Uv'),
            ], static fn (mixed $value): bool => null !== $value));
            $known = count($transfers);
            foreach ($page as $update) {
                $transfers[self::ledgerIdOf($update)] = $this->transferOf($update);
                $start = max($start, (int) $update['time']);
            }
            // A full page of one millisecond would be asked for again and again.
        } while (self::LEDGER_PAGE <= count($page) && count($transfers) > $known);
        $transfers = array_values(array_filter($transfers));
        usort($transfers, static fn (AccountTransfer $first, AccountTransfer $second): int => $first->occurredAt <=> $second->occurredAt);

        return $transfers;
    }

    /**
     * An entry's id on the ledger: its transaction's hash, the moment and the
     * kind of what it did to the account.
     *
     * @param array<string, mixed> $update
     */
    private static function ledgerIdOf(array $update): string
    {
        return sprintf('%s:%d:%s', $update['hash'], $update['time'], $update['delta']['type']);
    }

    /**
     * @param array<string, mixed> $update
     *
     * @return AccountTransfer|null none when it stayed inside the account
     */
    private function transferOf(array $update): ?AccountTransfer
    {
        $delta = $update['delta'];
        $id = self::ledgerIdOf($update);
        $at = self::dateOf($update['time']);
        // A system transaction has no hash of its own: zeros.
        $txId = 1 === preg_match('/^0x0*[1-9a-f]/i', (string) $update['hash']) ? (string) $update['hash'] : null;

        return match ($delta['type']) {
            'deposit' => self::movedOf($id, TransferDirection::In, (string) $delta['usdc'], 'USDC', $at, '0', null, $txId, $update),
            'withdraw' => self::movedOf($id, TransferDirection::Out, (string) $delta['usdc'], 'USDC', $at, (string) $delta['fee'], null, $txId, $update),
            // A sub-account's transfer says no fee.
            'internalTransfer', 'subAccountTransfer' => $this->sentOf($id, (string) $delta['usdc'], 'USDC', (string) ($delta['fee'] ?? '0'), $at, $update),
            // A fee paid in another token than the one sent is left in the data;
            // Hyperliquid's own docs name no token for it: USDC, its collateral.
            'spotTransfer', 'send' => $this->sentOf(
                $id,
                (string) $delta['amount'],
                $delta['token'],
                ($delta['feeToken'] ?? 'USDC') === $delta['token'] ? (string) $delta['fee'] : '0',
                $at,
                $update,
            ),
            default => null,
        };
    }

    /**
     * Money one address sent another: out when this one sent it, in when it
     * received it, none from itself to itself.
     *
     * @param array<string, mixed> $update
     */
    private function sentOf(
        string $id,
        string $amount,
        string $currencyCode,
        string $fee,
        DateTimeImmutable $at,
        array $update
    ): ?AccountTransfer {
        $sender = strtolower($update['delta']['user']);
        $receiver = strtolower($update['delta']['destination']);
        $self = strtolower((string) $this->address);
        if ($sender === $receiver) {
            return null;
        }

        return match ($self) {
            $sender => self::movedOf($id, TransferDirection::Out, $amount, $currencyCode, $at, $fee, $update['delta']['destination'], null, $update),
            $receiver => self::movedOf($id, TransferDirection::In, $amount, $currencyCode, $at, '0', $update['delta']['user'], null, $update),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $update
     *
     * @return AccountTransfer|null none for nothing moved
     */
    private static function movedOf(
        string $id,
        TransferDirection $direction,
        string $amount,
        string $currencyCode,
        DateTimeImmutable $at,
        string $fee,
        ?string $address,
        ?string $txId,
        array $update
    ): ?AccountTransfer {
        if (0 === preg_match('/[1-9]/', $amount)) {
            return null;
        }

        return new AccountTransfer($id, $direction, $amount, $currencyCode, $at, $fee, $address, $txId, $update);
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $portfolio
     * @param list<string>                                    $periods
     *
     * @return list<AccountBalance> one a moment, oldest first
     */
    private function historyOf(
        array $portfolio,
        array $periods
    ): array {
        $byPeriod = array_column($portfolio, 1, 0);
        $points = [];
        foreach ($periods as $period) {
            foreach ($byPeriod[$period]['accountValueHistory'] ?? [] as [$milliseconds, $value]) {
                $points[$milliseconds] = new AccountBalance((string) $value, 'USDC', null, self::dateOf($milliseconds), ['period' => $period]);
            }
        }
        ksort($points);

        return array_values($points);
    }

    /**
     * @param array<string, mixed> $fill
     */
    private static function fillOf(array $fill): AccountFill
    {
        return new AccountFill(
            (string) $fill['tid'],
            $fill['coin'],
            'A' === $fill['side'] ? FillSide::Sell : FillSide::Buy,
            (string) $fill['sz'],
            (string) $fill['px'],
            (string) $fill['fee'],
            $fill['feeToken'] ?? 'USDC',
            self::dateOf($fill['time']),
            isset($fill['oid']) ? (string) $fill['oid'] : null,
            self::decimal($fill['closedPnl'] ?? null),
            $fill,
        );
    }

    /**
     * @param array<string, mixed> $body
     *
     * @param bool $public what any visitor reads — the markets —, no account named
     *
     * @throws BrokerException unconfigured, out of reach, or refused
     */
    private function info(
        array $body,
        bool $public = false
    ): array {
        if (null === $this->httpClient || (! $public && ! $this->isConfigured())) {
            throw new BrokerNotConfiguredException('Hyperliquid is not configured: the address of the account is needed.');
        }

        try {
            $response = $this->httpClient->request('POST', rtrim($this->url, '/').'/info', ['json' => $body]);
            if (200 !== $response->getStatusCode()) {
                throw new BrokerException(sprintf('Hyperliquid refused %s: HTTP %d %s', $body['type'], $response->getStatusCode(), $response->getContent(false)));
            }

            return $response->toArray();
        } catch (ExceptionInterface $exception) {
            throw new BrokerException('Hyperliquid is out of reach: '.$exception->getMessage(), 0, $exception);
        }
    }

    private function isConfigured(): bool
    {
        return null !== $this->httpClient && '' !== (string) $this->address;
    }

    /**
     * The price a position is marked at: Hyperliquid gives none on it, only what
     * it is worth at that price (`positionValue`), for its size.
     *
     * @param array<string, mixed> $position
     */
    private static function markOf(array $position): ?string
    {
        $size = abs((float) $position['szi']);
        if (! isset($position['positionValue']) || $size <= 0.0) {
            return null;
        }

        return DecimalHelper::fromFloat((float) $position['positionValue'] / $size);
    }

    private static function decimal(mixed $value): ?string
    {
        return null === $value || '' === $value ? null : (string) $value;
    }

    private static function dateOf(int|string $milliseconds): DateTimeImmutable
    {
        $milliseconds = (int) $milliseconds;

        return DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000));
    }
}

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
use Wexample\SymfonyRemoteMarketBroker\Class\BrokerFees;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBroker\Interface\AccountBalanceReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\BalanceHistoryReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FeeReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\FillReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PositionReaderInterface;
use Wexample\SymfonyRemoteMarketBroker\Interface\PriceReaderInterface;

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
 */
class HyperliquidBroker implements AccountBalanceReaderInterface, BalanceHistoryReaderInterface, PositionReaderInterface, FillReaderInterface, FeeReaderInterface, PriceReaderInterface, RemoteInterface
{
    public const string DEFAULT_URL = 'https://api.hyperliquid.xyz';

    /** The fills one answer holds at most: a full one asks for the next. */
    private const int FILLS_PAGE = 2000;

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
                    null,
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
     * @param array<string, scalar> $body
     *
     * @throws BrokerException unconfigured, out of reach, or refused
     */
    private function info(array $body): array
    {
        if (! $this->isConfigured()) {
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

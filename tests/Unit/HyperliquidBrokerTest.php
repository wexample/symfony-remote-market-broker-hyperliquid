<?php

namespace Wexample\SymfonyRemoteMarketBrokerHyperliquid\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\StockExchange;
use Wexample\SymfonyRemoteMarketBroker\Enum\TransferDirection;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerNotConfiguredException;
use Wexample\SymfonyRemoteMarketBrokerHyperliquid\DependencyInjection\WexampleSymfonyRemoteMarketBrokerHyperliquidExtension;
use Wexample\SymfonyRemoteMarketBrokerHyperliquid\Service\HyperliquidBroker;

class HyperliquidBrokerTest extends TestCase
{
    use RemoteTestCaseTrait;

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $build = static fn (HttpClientInterface $client): HyperliquidBroker => new HyperliquidBroker($client, HyperliquidBroker::DEFAULT_URL, '0xabc', new ClientOptions(retries: 3, retryDelay: 30));

        $this->assertRemoteIsNamed($build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce($build);
        $this->assertRemoteReadsUnconfigured(static fn (HttpClientInterface $client): HyperliquidBroker => new HyperliquidBroker($client));
    }

    public function testAServerOutOfReachIsABrokerException(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new HyperliquidBroker($client, HyperliquidBroker::DEFAULT_URL, '0xabc', new ClientOptions()))->readBalance();
            $this->fail('No exception.');
        } catch (BrokerException $exception) {
            $this->assertNotInstanceOf(BrokerNotConfiguredException::class, $exception);
            $this->assertSame('Hyperliquid is out of reach: Could not resolve host', $exception->getMessage());
        }
    }

    public function testTheExtensionBuildsItFromTheBundlesConfiguration(): void
    {
        $broker = $this->buildRemoteService(new WexampleSymfonyRemoteMarketBrokerHyperliquidExtension(), HyperliquidBroker::class, ['options' => ['timeout' => 20]]);

        $this->assertEquals(new ClientOptions(timeout: 20), (new ReflectionProperty($broker, 'options'))->getValue($broker));
        $this->assertSame(HyperliquidBroker::DEFAULT_URL, (new ReflectionProperty($broker, 'url'))->getValue($broker));
    }

    /** @var list<array<string, mixed>> the bodies asked */
    private array $asked = [];

    public function testTheBalanceIsTheLastPointOfTheDay(): void
    {
        $balance = $this->broker([$this->portfolio()])->readBalance();

        $this->assertSame('214.326421', $balance->equity);
        $this->assertSame('USDC', $balance->currencyCode);
        $this->assertSame(1796575856213, (int) $balance->readAt->format('Uv'));
        $this->assertSame(['type' => 'portfolio', 'user' => '0xabc'], $this->asked[0]);
    }

    public function testTheHistoryJoinsEveryPeriodOncePerMomentSinceADate(): void
    {
        $history = [...$this->broker([$this->portfolio()])->readBalanceHistory(new DateTimeImmutable('@1796000000'))];

        $this->assertSame(
            [[1796032800059, '0.0'], [1796482800108, '214.419719'], [1796575856213, '214.326421']],
            array_map(static fn (AccountBalance $point): array => [(int) $point->readAt->format('Uv'), $point->equity], $history),
        );
    }

    public function testPositionsAreReadOnEveryPerpExchange(): void
    {
        $positions = [...$this->broker([
            [['name' => 'xyz'], null],
            ['assetPositions' => [['position' => ['coin' => 'BTC', 'szi' => '-0.002', 'entryPx' => '90000.0', 'unrealizedPnl' => '1.2', 'leverage' => ['type' => 'cross', 'value' => 3]]]]],
            ['assetPositions' => [['position' => ['coin' => 'xyz:ANT', 'szi' => '0.12', 'entryPx' => '120.28', 'positionValue' => '14.2776', 'unrealizedPnl' => '0.8424', 'leverage' => ['type' => 'cross', 'value' => 10]]], ['position' => ['coin' => 'xyz:GOLD', 'szi' => '0.0']]]],
        ])->readPositions()];

        $this->assertSame([['BTC', PositionSide::Short, '0.002', 3.0], ['xyz:ANT', PositionSide::Long, '0.12', 10.0]], array_map(
            static fn ($position): array => [$position->symbol, $position->side, $position->quantity, $position->leverage],
            $positions,
        ));
        // Marked at what it is worth for its size, none given without its value.
        $this->assertSame([null, '118.98'], array_map(static fn ($position): ?string => $position->markPrice, $positions));
        $this->assertSame(['type' => 'clearinghouseState', 'user' => '0xabc', 'dex' => 'xyz'], $this->asked[2]);
        $this->assertArrayNotHasKey('dex', $this->asked[1]);
    }

    public function testFillsAreReadPageAfterPageOnceEach(): void
    {
        $fill = static fn (int $tid, int $time, string $side): array => [
            'tid' => $tid, 'coin' => 'BTC', 'side' => $side, 'sz' => '0.00025', 'px' => '59620.0', 'fee' => '0.006707',
            'feeToken' => 'USDC', 'time' => $time, 'oid' => 7, 'closedPnl' => '0.0',
        ];
        $full = array_map(static fn (int $index): array => $fill($index, 1796000000000 + $index, 'B'), range(1, 2000));

        $fills = [...$this->broker([$full, [$fill(2000, 1796000002000, 'B'), $fill(2001, 1796000002001, 'A')]])->readFills(new DateTimeImmutable('@1796000000'))];

        $this->assertCount(2001, $fills);
        $this->assertSame(FillSide::Sell, end($fills)->side);
        $this->assertSame('0.006707', $fills[0]->fee);
        // The last millisecond asked again, inclusive: another fill may share it.
        $this->assertSame(1796000002000, $this->asked[1]['startTime']);
    }

    public function testAFullPageOfFillsOfOneMillisecondIsNotAskedForever(): void
    {
        $fill = static fn (int $tid, int $time): array => [
            'tid' => $tid, 'coin' => 'BTC', 'side' => 'B', 'sz' => '0.00025', 'px' => '59620.0', 'fee' => '0.006707',
            'feeToken' => 'USDC', 'time' => $time, 'oid' => 7, 'closedPnl' => '0.0',
        ];
        $fills = [...$this->brokerHolding([
            ...array_map(static fn (int $index): array => $fill($index, 1796000000000), range(1, 2000)),
            $fill(2001, 1796000000001),
        ])->readFills(new DateTimeImmutable('@1796000000'))];

        // Asked again from that millisecond, which gives nothing new, then from the next.
        $this->assertCount(2001, $fills);
        $this->assertSame([1796000000000, 1796000000000, 1796000000001], array_column($this->asked, 'startTime'));
    }

    public function testFillsSharingTheMillisecondAPageEndsOnAreAllRead(): void
    {
        $fill = static fn (int $tid, int $time): array => [
            'tid' => $tid, 'coin' => 'BTC', 'side' => 'B', 'sz' => '0.00025', 'px' => '59620.0', 'fee' => '0.006707',
            'feeToken' => 'USDC', 'time' => $time, 'oid' => 7, 'closedPnl' => '0.0',
        ];
        // An order that swept the book is filled several times in one block, at one time: the page ends on the first.
        $fills = [...$this->brokerHolding([
            ...array_map(static fn (int $index): array => $fill($index, 1796000000000 + $index), range(1, 2000)),
            $fill(2001, 1796000002000),
            $fill(2002, 1796000002000),
            $fill(2003, 1796000002001),
        ])->readFills(new DateTimeImmutable('@1796000000'))];

        $this->assertCount(2003, $fills);
        $this->assertSame(['2001', '2002', '2003'], array_map(static fn ($fill): string => $fill->externalId, array_slice($fills, -3)));
    }

    public function testFillsAreAskedFromTheEpochToo(): void
    {
        $this->assertSame([], [...$this->broker([[]])->readFills(new DateTimeImmutable('@0'))]);

        // A start Hyperliquid requires, zero included; no end is none sent.
        $this->assertSame(['type' => 'userFillsByTime', 'user' => '0xabc', 'startTime' => 0], $this->asked[0]);
    }

    public function testTransfersAreWhatCrossesTheAccountsEdge(): void
    {
        $other = '0x1111111111111111111111111111111111111111';
        $entry = static fn (string $hash, int $time, array $delta): array => ['time' => $time, 'hash' => $hash, 'delta' => $delta];
        $transfers = [...$this->broker([[
            $entry('0xd1', 1796000000001, ['type' => 'deposit', 'usdc' => '250.0']),
            $entry('0xa1', 1796000000002, ['type' => 'accountClassTransfer', 'usdc' => '50.0', 'toPerp' => true]),
            $entry('0x51', 1796000000003, ['type' => 'send', 'user' => '0xABC', 'destination' => '0xabc', 'sourceDex' => '', 'destinationDex' => 'xyz', 'token' => 'USDC', 'amount' => '20.0', 'usdcValue' => '20.0', 'fee' => '0.0', 'nativeTokenFee' => '0.0', 'nonce' => 1, 'feeToken' => 'USDC']),
            $entry('0x52', 1796000000004, ['type' => 'send', 'user' => '0xABC', 'destination' => $other, 'sourceDex' => 'spot', 'destinationDex' => 'spot', 'token' => 'USDC', 'amount' => '30.0', 'usdcValue' => '30.0', 'fee' => '1.0', 'nativeTokenFee' => '0.0', 'nonce' => 2, 'feeToken' => 'USDC']),
            $entry('0x53', 1796000000005, ['type' => 'spotTransfer', 'token' => 'HYPE', 'amount' => '2.5', 'usdcValue' => '100.0', 'user' => $other, 'destination' => '0xabc', 'fee' => '0.0', 'nativeTokenFee' => '0.0', 'nonce' => null, 'feeToken' => 'USDC']),
            $entry('0x54', 1796000000006, ['type' => 'spotTransfer', 'token' => 'HYPE', 'amount' => '1.0', 'usdcValue' => '40.0', 'user' => '0xabc', 'destination' => '0x2222222222222222222222222222222222222222', 'fee' => '1.0', 'nativeTokenFee' => '0.0', 'nonce' => null, 'feeToken' => 'USDC']),
            $entry('0x55', 1796000000007, ['type' => 'internalTransfer', 'usdc' => '10.0', 'user' => '0xabc', 'destination' => $other, 'fee' => '0.0']),
            $entry('0x56', 1796000000008, ['type' => 'subAccountTransfer', 'usdc' => '15.0', 'user' => $other, 'destination' => '0xabc']),
            $entry('0x57', 1796000000009, ['type' => 'vaultDeposit', 'vault' => $other, 'usdc' => '5.0']),
            $entry('0x58', 1796000000010, ['type' => 'liquidation', 'liquidatedNtlPos' => '100.0', 'accountValue' => '3.0', 'leverageType' => 'Cross', 'liquidatedPositions' => []]),
            $entry('0x59', 1796000000011, ['type' => 'cStakingTransfer', 'token' => 'HYPE', 'amount' => '1.0', 'isDeposit' => true]),
            $entry('0x5a', 1796000000012, ['type' => 'somethingNew', 'usdc' => '1.0']),
            $entry('0xe1', 1796000000013, ['type' => 'withdraw', 'usdc' => '99.0', 'nonce' => 1796000000013, 'fee' => '1.0']),
        ]])->readTransfers(new DateTimeImmutable('@1796000000'), new DateTimeImmutable('@1796000100'))];

        $this->assertSame([
            [TransferDirection::In, '250.0', 'USDC', '0', null, '0xd1'],
            [TransferDirection::Out, '30.0', 'USDC', '1.0', $other, null],
            [TransferDirection::In, '2.5', 'HYPE', '0', $other, null],
            // To HyperEVM, its fee paid in USDC: not in HYPE.
            [TransferDirection::Out, '1.0', 'HYPE', '0', '0x2222222222222222222222222222222222222222', null],
            [TransferDirection::Out, '10.0', 'USDC', '0.0', $other, null],
            [TransferDirection::In, '15.0', 'USDC', '0', $other, null],
            [TransferDirection::Out, '99.0', 'USDC', '1.0', null, '0xe1'],
        ], array_map(
            static fn ($transfer): array => [$transfer->direction, $transfer->amount, $transfer->currencyCode, $transfer->fee, $transfer->address, $transfer->txId],
            $transfers,
        ));
        $this->assertSame('0xd1:1796000000001:deposit', $transfers[0]->externalId);
        $this->assertSame(1796000000013, (int) end($transfers)->occurredAt->format('Uv'));
        $this->assertSame(
            ['type' => 'userNonFundingLedgerUpdates', 'user' => '0xabc', 'startTime' => 1796000000000, 'endTime' => 1796000100000],
            $this->asked[0],
        );
    }

    public function testTransfersAreReadPageAfterPageOnceEach(): void
    {
        $deposit = static fn (int $index): array => ['time' => 1796000000000 + $index, 'hash' => sprintf('0x%064x', $index), 'delta' => ['type' => 'deposit', 'usdc' => '1.0']];
        $full = array_map($deposit, range(1, 500));

        $transfers = [...$this->broker([$full, [$deposit(500), $deposit(501)]])->readTransfers(new DateTimeImmutable('@0'))];

        $this->assertCount(501, $transfers);
        // The last millisecond asked again, inclusive: another entry may share it.
        $this->assertSame(1796000000500, $this->asked[1]['startTime']);
        $this->assertSame(0, $this->asked[0]['startTime']);
        $this->assertArrayNotHasKey('endTime', $this->asked[0]);
        $this->assertCount(2, $this->asked);
    }

    public function testAFullPageOfOneMillisecondIsNotAskedForever(): void
    {
        $page = array_map(static fn (int $index): array => ['time' => 1796000000000, 'hash' => sprintf('0x%064x', $index), 'delta' => ['type' => 'deposit', 'usdc' => '1.0']], range(1, 500));

        $transfers = [...$this->broker([$page, $page])->readTransfers(new DateTimeImmutable('@1796000000'))];

        $this->assertCount(500, $transfers);
        $this->assertCount(2, $this->asked);
    }

    public function testAnAddressHyperliquidDoesNotKnowIsDown(): void
    {
        $this->assertSame(RemoteState::Down, $this->broker([['role' => 'missing']])->checkStatus()->state);
        $this->assertSame(RemoteState::Up, $this->broker([['role' => 'user']])->checkStatus()->state);
    }

    public function testWithoutAnAddressItReadsUnconfiguredAndReadsNothing(): void
    {
        $broker = new HyperliquidBroker(new MockHttpClient([]), HyperliquidBroker::DEFAULT_URL, '');

        $this->assertSame(RemoteState::Unconfigured, $broker->checkStatus()->state);
        $this->expectException(BrokerException::class);
        $broker->readBalance();
    }

    public function testARefusalIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('HTTP 422');
        $this->broker([new MockResponse('Failed to deserialize', ['http_code' => 422])])->readBalance();
    }

    public function testFeesAreTheAccountsOwnOnPerpetualsAndOnSpot(): void
    {
        $fees = ['userCrossRate' => '0.00045', 'userAddRate' => '0.00015', 'userSpotCrossRate' => '0.0007', 'userSpotAddRate' => '0.0004'];

        $perpetual = $this->broker([$fees])->readFees(MarketKind::Perpetual);
        $spot = $this->broker([$fees])->readFees(MarketKind::Spot);

        $this->assertSame([0.00015, 0.00045, 'USDC'], [$perpetual->makerRate, $perpetual->takerRate, $perpetual->currencyCode]);
        $this->assertSame([0.0004, 0.0007], [$spot->makerRate, $spot->takerRate]);
        $this->expectException(BrokerException::class);
        $this->broker([$fees])->readFees(MarketKind::Stock);
    }

    public function testAPriceIsReadOnTheExchangeTheSymbolNames(): void
    {
        $this->assertSame('45986.5', $this->broker([['BTC' => '45986.5']])->readPrice('BTC'));
        $this->assertSame(['type' => 'allMids'], end($this->asked));

        $this->assertSame('127.165', $this->broker([['xyz:ANT' => '127.165']])->readPrice('xyz:ANT'));
        $this->assertSame(['type' => 'allMids', 'dex' => 'xyz'], end($this->asked));

        $this->expectException(BrokerException::class);
        $this->broker([['BTC' => '1']])->readPrice('NOPE');
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function portfolio(): array
    {
        return [
            ['day', ['accountValueHistory' => [[1796482800108, '214.419719'], [1796575856213, '214.326421']]]],
            ['week', ['accountValueHistory' => [[1795971056213, '0.0'], [1796575856213, '214.326421']]]],
            ['allTime', ['accountValueHistory' => [[1796032800059, '0.0'], [1796575856213, '214.326421']]]],
            ['perpDay', ['accountValueHistory' => [[1796575856213, '2.985916']]]],
        ];
    }

    public function testItsMarketsAreItsPerpetualsOnEveryExchangeAndItsSpotPairs(): void
    {
        $markets = $this->broker([
            [null, ['name' => 'xyz']],
            ['universe' => [['name' => 'BTC', 'szDecimals' => 5, 'maxLeverage' => 40], ['name' => 'OLD', 'szDecimals' => 0, 'maxLeverage' => 3, 'isDelisted' => true]]],
            ['universe' => [['name' => 'xyz:GOLD', 'szDecimals' => 4, 'maxLeverage' => 25]]],
            ['tokens' => [['name' => 'USDC', 'index' => 0, 'szDecimals' => 8], ['name' => 'PURR', 'index' => 1, 'szDecimals' => 0]], 'universe' => [['name' => 'PURR/USDC', 'tokens' => [1, 0], 'index' => 0]]],
        ])->readMarkets();

        $this->assertSame(['BTC', 'xyz:GOLD', 'PURR/USDC'], array_map(static fn ($market): string => $market->symbol, $markets));
        $this->assertSame(['GOLD', 'USDC', MarketKind::Perpetual, '10', '0.0001', 25.0], [$markets[1]->baseAsset, $markets[1]->quoteAsset, $markets[1]->kind, $markets[1]->minNotional, $markets[1]->quantityStep, $markets[1]->maxLeverage]);
        $this->assertSame(['PURR', MarketKind::Spot, '1'], [$markets[2]->baseAsset, $markets[2]->kind, $markets[2]->quantityStep]);
        $this->assertSame(['type' => 'meta', 'dex' => 'xyz'], $this->asked[2]);
    }

    public function testTheExchangeOfAShareIsTheFirstNamedBeforeItsCode(): void
    {
        $exchangeOf = fn (string $written): ?StockExchange => $this->broker([['category' => 'stocks', 'description' => $written]])->readStockExchange('xyz:ONE');

        $this->assertSame(StockExchange::Seoul, $exchangeOf('SKHYNIX references 1 SK hynix Inc. common share (KRX: 000660). The oracle converts the KRW share price to USD.'));
        $this->assertSame(['type' => 'perpAnnotation', 'coin' => 'xyz:ONE'], $this->asked[0]);
        $this->assertSame(StockExchange::Shanghai, $exchangeOf('CXMT references 1 CXMT Corporation A-share (SSE STAR: 688825).'));
        // A fund of Korean shares is quoted in New York; an American share of a Finnish company too, whatever is said after.
        $this->assertSame(StockExchange::NewYork, $exchangeOf('EWY references 1 share of the iShares MSCI South Korea ETF (NYSE Arca: EWY), quoted in USD.'));
        $this->assertSame(StockExchange::NewYork, $exchangeOf('NOK references 1 ADS (NYSE: NOK) of a company also listed at home (Nasdaq Helsinki: NOKIA).'));
        // An index names none.
        $this->assertNull($exchangeOf('KR200 references the native KRW level of the Korea 200, a capitalization-weighted index (no FX conversion).'));
    }

    public function testAMarketNothingIsWrittenOfNamesNoExchangeAndOneUnknownIsRefused(): void
    {
        $this->assertNull($this->broker([null])->readStockExchange('mkts:BVIV'));

        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('HTTP 500');
        $this->broker([new MockResponse('null', ['http_code' => 500])])->readStockExchange('xyz:NOPE');
    }

    public function testAnExchangeNotKnownIsToldRatherThanPassed(): void
    {
        $this->expectException(BrokerException::class);
        $this->expectExceptionMessage('Hyperliquid says xyz:ONE is quoted on "HOSE", an exchange not known here.');
        $this->broker([['description' => 'ONE references 1 share of a company (HOSE: ONE).']])->readStockExchange('xyz:ONE');
    }

    public function testCandlesAreTheBarsOpenedInTheWindowOldestFirst(): void
    {
        $bar = static fn (int $t, string $close): array => ['t' => $t, 'T' => $t + 3599999, 's' => 'xyz:GOLD', 'i' => '1h', 'o' => '3726.8', 'c' => $close, 'h' => '3732.6', 'l' => '3720.8', 'v' => '3329.2409', 'n' => 17474];

        // Hyperliquid gives the bar `from` falls in too, opened before it.
        $candles = $this->broker([[$bar(1797242400000, '1'), $bar(1797246000000, '2'), $bar(1797249600000, '3')]])
            ->readCandles('xyz:GOLD', 3600, new DateTimeImmutable('@1797243000'), new DateTimeImmutable('@1797253200'));

        $this->assertSame([[1797246000000, '2'], [1797249600000, '3']], array_map(
            static fn ($candle): array => [(int) $candle->openedAt->format('Uv'), $candle->close],
            $candles,
        ));
        $this->assertSame([3600, '3726.8', '3732.6', '3720.8', '3329.2409'], [$candles[0]->seconds, $candles[0]->open, $candles[0]->high, $candles[0]->low, $candles[0]->volume]);
        // A builder's market asked by its own name, no exchange apart.
        $this->assertSame(
            ['type' => 'candleSnapshot', 'req' => ['coin' => 'xyz:GOLD', 'interval' => '1h', 'startTime' => 1797243000000, 'endTime' => 1797253200000]],
            $this->asked[0],
        );
    }

    public function testEachWidthIsAskedAsHyperliquidsInterval(): void
    {
        $broker = $this->broker(array_fill(0, 7, []));
        foreach ([60, 300, 900, 3600, 14400, 86400, 604800] as $seconds) {
            $this->assertSame([], $broker->readCandles('BTC', $seconds, new DateTimeImmutable('@1797000000')));
        }

        $this->assertSame(['1m', '5m', '15m', '1h', '4h', '1d', '1w'], array_map(static fn (array $body): string => $body['req']['interval'], $this->asked));
        // To the present: no end asked.
        $this->assertArrayNotHasKey('endTime', $this->asked[0]['req']);
    }

    public function testAWidthHyperliquidDoesNotGiveIsABrokerException(): void
    {
        $this->expectException(BrokerException::class);
        $this->broker([])->readCandles('BTC', 120, new DateTimeImmutable('@1797000000'));
    }

    public function testCandlesNeedNoAddress(): void
    {
        $broker = new HyperliquidBroker(new MockHttpClient([new MockResponse(json_encode([['t' => 1797000000000, 'o' => '1', 'c' => '2', 'h' => '3', 'l' => '0.5', 'v' => '9']]))]), HyperliquidBroker::DEFAULT_URL, '');

        $this->assertCount(1, $broker->readCandles('BTC', 60, new DateTimeImmutable('@1797000000')));
    }

    public function testAFullAnswerOfCandlesAsksForTheOlderOnes(): void
    {
        $bar = static fn (int $index): array => ['t' => 1797000000000 + $index * 60000, 'o' => '1', 'c' => '1', 'h' => '1', 'l' => '1', 'v' => '1'];
        // The window's latest 5000, then what is kept before them.
        $latest = array_map($bar, range(201, 5200));
        $older = array_map($bar, range(1, 200));

        $candles = $this->broker([$latest, $older])->readCandles('BTC', 60, new DateTimeImmutable('@1797000000'));

        $this->assertCount(5200, $candles);
        $this->assertSame(1797000060000, (int) $candles[0]->openedAt->format('Uv'));
        $this->assertSame(1797000000000 + 5200 * 60000, (int) end($candles)->openedAt->format('Uv'));
        $this->assertSame(1797000000000 + 201 * 60000 - 1, $this->asked[1]['req']['endTime']);
        $this->assertSame(1797000000000, $this->asked[1]['req']['startTime']);
        $this->assertCount(2, $this->asked);
    }

    /**
     * @param list<mixed> $answers each a body to send as JSON, or a MockResponse
     */
    private function broker(array $answers): HyperliquidBroker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->asked[] = json_decode($options['body'], true);
            $answer = array_shift($answers);

            return $answer instanceof MockResponse ? $answer : new MockResponse(json_encode($answer));
        });

        return new HyperliquidBroker($client, HyperliquidBroker::DEFAULT_URL, '0xabc');
    }

    /**
     * A broker whose fills are answered as Hyperliquid says it does: those from `startTime` on, that millisecond
     * included, 2000 at most.
     *
     * @param list<array<string, mixed>> $fills oldest first
     */
    private function brokerHolding(array $fills): HyperliquidBroker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($fills): MockResponse {
            $this->asked[] = $body = json_decode($options['body'], true);

            return new MockResponse(json_encode(array_slice(array_values(array_filter(
                $fills,
                static fn (array $fill): bool => $fill['time'] >= $body['startTime']
            )), 0, 2000)));
        });

        return new HyperliquidBroker($client, HyperliquidBroker::DEFAULT_URL, '0xabc');
    }
}

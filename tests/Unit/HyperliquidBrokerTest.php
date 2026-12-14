<?php

namespace Wexample\SymfonyRemoteMarketBrokerHyperliquid\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\SymfonyRemoteMarketBroker\Class\AccountBalance;
use Wexample\SymfonyRemoteMarketBroker\Enum\FillSide;
use Wexample\SymfonyRemoteMarketBroker\Enum\MarketKind;
use Wexample\SymfonyRemoteMarketBroker\Enum\PositionSide;
use Wexample\SymfonyRemoteMarketBroker\Exception\BrokerException;
use Wexample\SymfonyRemoteMarketBrokerHyperliquid\Service\HyperliquidBroker;

class HyperliquidBrokerTest extends TestCase
{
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
        $this->assertSame(1796000002001, $this->asked[1]['startTime']);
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
}

<?php

namespace App\Services\MarketData;

use App\Contracts\MarketDataProviderInterface;
use App\Services\MarketData\Providers\DemoMarketDataProvider;
use App\Services\MarketData\Providers\HistoricalReplayProvider;
use App\Services\MarketData\Providers\UpstoxMarketDataProvider;
use InvalidArgumentException;

class MarketDataProviderManager
{
    public function __construct(
        private readonly DemoMarketDataProvider $demoProvider,
        private readonly HistoricalReplayProvider $historicalReplayProvider,
        private readonly UpstoxMarketDataProvider $upstoxProvider,
    ) {}

    public function provider(?string $code = null): MarketDataProviderInterface
    {
        $target = strtolower(trim($code ?: (string) config('trading.market_data.primary_provider', 'upstox')));

        return match ($target) {
            'upstox' => $this->upstoxProvider,
            'demo' => $this->demoProvider,
            'historical_replay' => $this->historicalReplayProvider,
            default => throw new InvalidArgumentException(sprintf('Unsupported market data provider "%s".', $target)),
        };
    }

    /**
     * @return array<string, string>
     */
    public function availableProviders(): array
    {
        return [
            'upstox' => 'Upstox API v2 (NSE Read-Only Market Data)',
            'demo' => 'Simulated Demo Provider',
            'historical_replay' => 'Local Historical Replay Store',
        ];
    }
}

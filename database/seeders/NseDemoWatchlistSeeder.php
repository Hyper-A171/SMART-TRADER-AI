<?php

namespace Database\Seeders;

use App\Models\Instrument;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class NseDemoWatchlistSeeder extends Seeder
{
    /**
     * Seed simulated demo NSE equity watchlist instruments.
     * Note: These reference prices are DEMO DATA for paper-trading simulation only, not live NSE feeds.
     */
    public function run(): void
    {
        $now = Carbon::now();

        $demoStocks = [
            [
                'symbol' => 'NHPC',
                'name' => 'NHPC Limited (DEMO)',
                'sector' => 'Power',
                'last_price' => 88.50,
                'previous_close' => 87.20,
            ],
            [
                'symbol' => 'PNB',
                'name' => 'Punjab National Bank (DEMO)',
                'sector' => 'Banking',
                'last_price' => 104.25,
                'previous_close' => 103.10,
            ],
            [
                'symbol' => 'TATASTEEL',
                'name' => 'Tata Steel Limited (DEMO)',
                'sector' => 'Metals',
                'last_price' => 148.60,
                'previous_close' => 147.00,
            ],
            [
                'symbol' => 'BANKBARODA',
                'name' => 'Bank of Baroda (DEMO)',
                'sector' => 'Banking',
                'last_price' => 242.40,
                'previous_close' => 240.15,
            ],
            [
                'symbol' => 'ONGC',
                'name' => 'Oil and Natural Gas Corporation (DEMO)',
                'sector' => 'Energy',
                'last_price' => 268.80,
                'previous_close' => 266.50,
            ],
            [
                'symbol' => 'WIPRO',
                'name' => 'Wipro Limited (DEMO)',
                'sector' => 'IT Services',
                'last_price' => 294.50,
                'previous_close' => 291.90,
            ],
            [
                'symbol' => 'NTPC',
                'name' => 'NTPC Limited (DEMO)',
                'sector' => 'Power',
                'last_price' => 362.00,
                'previous_close' => 359.25,
            ],
            [
                'symbol' => 'ITC',
                'name' => 'ITC Limited (DEMO)',
                'sector' => 'FMCG',
                'last_price' => 472.30,
                'previous_close' => 469.80,
            ],
            [
                'symbol' => 'COALINDIA',
                'name' => 'Coal India Limited (DEMO)',
                'sector' => 'Mining',
                'last_price' => 418.75,
                'previous_close' => 415.40,
            ],
            [
                'symbol' => 'SBIN',
                'name' => 'State Bank of India (DEMO)',
                'sector' => 'Banking',
                'last_price' => 785.00,
                'previous_close' => 780.25,
            ],
        ];

        $marketData = app(MarketDataService::class);

        foreach ($demoStocks as $stock) {
            $instrument = Instrument::query()->updateOrCreate(
                [
                    'exchange' => 'NSE',
                    'symbol' => $stock['symbol'],
                ],
                [
                    'name' => $stock['name'],
                    'series' => 'EQ',
                    'sector' => $stock['sector'],
                    'lot_size' => 1,
                    'tick_size' => 0.0500,
                    'last_price' => $stock['last_price'],
                    'previous_close' => $stock['previous_close'],
                    'is_watchlist' => true,
                    'is_active' => true,
                    'is_demo_data' => true,
                    'price_updated_at' => $now,
                ]
            );

            $marketData->seedDemoCandles($instrument, '1d', 90);
            $marketData->seedDemoCandles($instrument, '15m', 90);
        }
    }
}

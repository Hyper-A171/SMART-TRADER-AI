<?php

namespace Tests\Feature;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\MarketQuote;
use App\Models\PaperPortfolio;
use App\Models\User;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterRemediationDashboardUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_market_paper_dashboard_shows_live_labels_and_uses_live_quotes(): void
    {
        $owner = User::factory()->admin()->create();
        $portfolioService = app(VirtualPortfolioService::class);
        $livePortfolio = $portfolioService->getOrCreateLiveMarketPaperPortfolio($owner);
        $portfolioService->selectActivePortfolio($owner, $livePortfolio->id);

        $quoted = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Ltd',
            'sector' => 'Power',
            'last_price' => 88.00,
            'previous_close' => 87.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => false,
            'data_source' => 'upstox',
            'price_updated_at' => now(),
        ]);

        MarketQuote::query()->create([
            'instrument_id' => $quoted->id,
            'provider_code' => 'upstox',
            'data_source' => 'upstox',
            'last_price' => 94.50,
            'previous_close' => 87.00,
            'exchange_timestamp' => now()->subSeconds(5),
            'received_at' => now(),
            'is_demo' => false,
            'quality_status' => 'VALID',
        ]);

        $unquoted = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank',
            'sector' => 'Banking',
            'last_price' => 785.00,
            'previous_close' => 780.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        $resp = $this->actingAs($owner)->get('/dashboard')->assertOk();

        $resp->assertDontSee('LTP (Demo)');
        $resp->assertSee('LTP (Live Quote)');
        $resp->assertSee('LIVE QUOTE');
        $resp->assertDontSee('DEMO REFERENCE PRICES');
        $resp->assertSee('Paper automation OFF');
        $resp->assertSee('Server scan (IST)');
        $resp->assertSee('SBIN - Unavailable');
        $this->assertSame(1, preg_match('~<script>\s*(\(function\s*\(\).*?getSelectedMarketPrice.*?)</script>~s', $resp->getContent(), $script));
        $process = proc_open(['node', '--check'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fwrite($pipes[0], $script[1]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $resp->assertSee('₹94.50');
        $resp->assertSee('Unavailable');
        $resp->assertSee('navbar-toggler');
        $resp->assertSee('normalizeCandlesForLwc');
        $resp->assertSee('portfolio_id='.$livePortfolio->id);
        $this->assertNotNull($unquoted->id);
    }

    public function test_dashboard_and_candles_honor_owned_portfolio_id_and_block_foreign_portfolio(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $portfolioService = app(VirtualPortfolioService::class);
        $demo = $portfolioService->getOrCreateDefaultPortfolio($owner);
        $replay = PaperPortfolio::query()->create([
            'user_id' => $owner->id,
            'name' => 'Replay Console',
            'starting_capital' => 1000.00,
            'available_cash' => 1000.00,
            'reserved_cash' => 0.00,
            'invested_capital' => 0.00,
            'realised_pnl' => 0.00,
            'unrealised_pnl' => 0.00,
            'total_charges' => 0.00,
            'virtual_balance' => 1000.00,
            'daily_realised_pnl' => 0.00,
            'daily_pnl_date' => now()->toDateString(),
            'max_daily_loss_pct' => 3.00,
            'risk_per_trade_pct' => 1.00,
            'is_active' => true,
            'is_paper_only' => true,
            'data_mode' => 'HISTORICAL_REPLAY',
        ]);
        $foreign = $portfolioService->getOrCreateDefaultPortfolio($other);

        $stock = Instrument::query()->create([
            'symbol' => 'ITC',
            'exchange' => 'NSE',
            'name' => 'ITC Ltd (DEMO)',
            'sector' => 'FMCG',
            'last_price' => 450.00,
            'previous_close' => 448.00,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
            'data_source' => 'demo_simulated',
            'price_updated_at' => now(),
        ]);

        MarketCandle::query()->create([
            'instrument_id' => $stock->id,
            'timeframe' => '1d',
            'candle_time' => now()->subDays(2)->format('Y-m-d H:i:s'),
            'open' => 445.0,
            'high' => 452.0,
            'low' => 444.0,
            'close' => 450.0,
            'volume' => 10000,
            'source' => 'demo_simulated',
            'is_demo' => true,
            'is_completed' => true,
        ]);

        $this->actingAs($owner)
            ->get('/dashboard?portfolio_id='.$replay->id)
            ->assertOk()
            ->assertSee('REPLAY DATA')
            ->assertSee('portfolio_id='.$replay->id);

        $this->actingAs($owner)
            ->get('/dashboard?portfolio_id='.$foreign->id)
            ->assertForbidden();

        $this->actingAs($owner)
            ->getJson('/market-data/candles?instrument_id='.$stock->id.'&timeframe=1d&portfolio_id='.$demo->id)
            ->assertOk();

        $this->actingAs($owner)
            ->getJson('/market-data/candles?instrument_id='.$stock->id.'&timeframe=1d&portfolio_id='.$foreign->id)
            ->assertForbidden();
    }

    public function test_live_market_paper_portfolio_is_primary_default_ahead_of_demo(): void
    {
        $owner = User::factory()->admin()->create();
        $portfolioService = app(VirtualPortfolioService::class);

        $demo = $portfolioService->getOrCreateDefaultPortfolio($owner);
        $live = $portfolioService->getOrCreateLiveMarketPaperPortfolio($owner);

        $this->assertSame($live->id, $portfolioService->getOrCreateDefaultPortfolio($owner)->id);
        $orderedIds = $portfolioService->getUserPortfolios($owner)->pluck('id')->all();
        $this->assertSame([$live->id, $demo->id], $orderedIds);

        $this->actingAs($owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Mode: LIVE_MARKET_PAPER');
    }
}

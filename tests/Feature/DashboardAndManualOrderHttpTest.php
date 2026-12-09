<?php

namespace Tests\Feature;

use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAndManualOrderHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_1000_inr_paper_portfolio_and_shows_dashboard(): void
    {
        $response = $this->post('/register', [
            'name' => 'Aarav Trader',
            'email' => 'aarav@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();

        $user = User::query()->where('email', 'aarav@example.com')->firstOrFail();
        $portfolio = PaperPortfolio::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertEqualsWithDelta(1000.00, (float) $portfolio->starting_capital, 0.0001);

        $dashboard = $this->get('/dashboard');
        $dashboard->assertOk();
        $dashboard->assertSee('PAPER ONLY');
        $dashboard->assertSee('REAL TRADING DISABLED');
        $dashboard->assertSee('1,000.00');
    }

    public function test_authenticated_user_can_place_manual_buy_and_sell_via_http(): void
    {
        $user = User::factory()->create();
        $stock = Instrument::query()->create([
            'symbol' => 'NHPC',
            'exchange' => 'NSE',
            'name' => 'NHPC Limited (DEMO)',
            'series' => 'EQ',
            'last_price' => 90.0000,
            'previous_close' => 89.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);

        $this->actingAs($user);

        $buyResp = $this->post('/paper-orders', [
            'instrument_id' => $stock->id,
            'side' => 'BUY',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 5,
            'stop_loss_price' => 88.50,
            'target_price' => 94.00,
            'idempotency_key' => 'http-buy-1',
        ]);

        $buyResp->assertRedirect('/dashboard');
        $buyResp->assertSessionHasNoErrors();

        $this->post('/watchlist/'.$stock->id.'/demo-price', [
            'demo_price' => 93.00,
        ])->assertRedirect('/dashboard');

        $sellResp = $this->post('/paper-orders', [
            'instrument_id' => $stock->id,
            'side' => 'SELL',
            'order_type' => 'MARKET',
            'trading_style' => 'INTRADAY',
            'quantity' => 5,
            'idempotency_key' => 'http-sell-1',
        ]);

        $sellResp->assertRedirect('/dashboard');
        $sellResp->assertSessionHasNoErrors();

        $dashboard = $this->get('/dashboard');
        $dashboard->assertOk();
        $dashboard->assertSee('NHPC');
        $dashboard->assertSee('100.0% Win');
    }
}

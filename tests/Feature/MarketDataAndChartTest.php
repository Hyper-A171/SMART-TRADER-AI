<?php

namespace Tests\Feature;

use App\Models\Instrument;
use App\Models\MarketCandle;
use App\Models\TechnicalIndicator;
use App\Models\User;
use App\Services\MarketData\MarketDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class MarketDataAndChartTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->admin()->create();
        $this->instrument = Instrument::query()->create([
            'symbol' => 'SBIN',
            'exchange' => 'NSE',
            'name' => 'State Bank of India (DEMO)',
            'series' => 'EQ',
            'last_price' => 785.0000,
            'previous_close' => 780.0000,
            'is_watchlist' => true,
            'is_active' => true,
            'is_demo_data' => true,
        ]);
    }

    public function test_candles_endpoint_generates_demo_candles_and_computes_indicators(): void
    {
        $this->actingAs($this->user);

        $response = $this->getJson('/market-data/candles?instrument_id='.$this->instrument->id.'&timeframe=1d');
        $response->assertOk();
        $response->assertJsonPath('instrument.symbol', 'SBIN');
        $response->assertJsonPath('is_demo_candles', true);

        $data = $response->json();
        $this->assertCount(90, $data['candles']);
        $this->assertNotNull($data['latest']['sma_20']);
        $this->assertNotNull($data['latest']['ema_9']);
        $this->assertNotNull($data['latest']['rsi_14']);
        $this->assertNotNull($data['latest']['macd']);
        $this->assertNotNull($data['latest']['vwap']);
        $this->assertNotNull($data['latest']['atr_14']);
        $this->assertNotNull($data['latest']['adx_14']);
        $this->assertNotNull($data['latest']['bb_upper']);
        $this->assertNotNull($data['latest']['rvol_20']);

        $this->assertSame(90, MarketCandle::query()->where('instrument_id', $this->instrument->id)->count());
        $this->assertGreaterThan(0, TechnicalIndicator::query()->where('instrument_id', $this->instrument->id)->count());
    }

    public function test_csv_import_stores_real_non_demo_candles_and_updates_instrument_price(): void
    {
        $this->actingAs($this->user);

        $rows = ['candle_time,open,high,low,close,volume'];
        for ($i = 1; $i <= 40; $i++) {
            $day = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $date = sprintf('2026-01-%s 15:30:00', $i <= 31 ? $day : '0'.($i - 31));
            if ($i > 31) {
                $date = sprintf('2026-02-%s 15:30:00', str_pad((string) ($i - 31), 2, '0', STR_PAD_LEFT));
            }
            $open = 750 + $i;
            $close = $open + 2;
            $high = $close + 1;
            $low = $open - 1;
            $rows[] = sprintf('%s,%.2f,%.2f,%.2f,%.2f,%d', $date, $open, $high, $low, $close, 100000 + ($i * 500));
        }

        $file = UploadedFile::fake()->createWithContent('sbin_1d.csv', implode("\n", $rows));

        $resp = $this->post('/market-data/import-csv', [
            'instrument_id' => $this->instrument->id,
            'timeframe' => '1d',
            'csv_file' => $file,
        ]);

        $resp->assertRedirect('/dashboard?chart_instrument='.$this->instrument->id.'&timeframe=1d');
        $resp->assertSessionHasNoErrors();

        $this->instrument->refresh();
        $this->assertFalse($this->instrument->is_demo_data);
        $this->assertEqualsWithDelta(792.00, (float) $this->instrument->last_price, 0.0001);
        $this->assertSame(40, MarketCandle::query()->where('is_demo', false)->count());
    }

    public function test_csv_import_rejects_invalid_ohlc_rows(): void
    {
        $service = app(MarketDataService::class);
        $csv = "date,open,high,low,close,volume\n2026-02-01,100,90,95,98,1000\n";

        $this->expectException(\InvalidArgumentException::class);
        $service->importCsvCandles($this->instrument, '1d', $csv);
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\MonitorPaperPositionsJob;
use App\Jobs\RunAutomatedStrategyJob;
use App\Models\Instrument;
use App\Models\PaperPortfolio;
use App\Models\TradingStrategy;
use App\Models\UserStrategySetting;
use Illuminate\Console\Command;

class RunAutomatedPaperTradingCommand extends Command
{
    protected $signature = 'trading:run-automation {--timeframe=15m : Candle timeframe to evaluate}';

    protected $description = 'Monitor open paper positions for SL/Target exits and evaluate auto-enabled paper trading strategies.';

    public function handle(): int
    {
        if (config('trading.real_trading_enabled', false) !== false || ! config('trading.paper_only', true)) {
            $this->error('Real trading is permanently disabled.');

            return self::FAILURE;
        }

        $timeframe = (string) $this->option('timeframe');

        $portfolios = PaperPortfolio::query()
            ->where('is_active', true)
            ->where('is_paper_only', true)
            ->get();

        $strategies = TradingStrategy::query()
            ->where('status', 'ACTIVE')
            ->where('is_experimental', false)
            ->get();

        $instruments = Instrument::query()
            ->active()
            ->watchlist()
            ->get();

        $dispatched = 0;

        foreach ($portfolios as $portfolio) {
            MonitorPaperPositionsJob::dispatchSync($portfolio->id);

            $userSettings = UserStrategySetting::query()
                ->where('user_id', $portfolio->user_id)
                ->get()
                ->keyBy('strategy_id');

            foreach ($strategies as $strategy) {
                $setting = $userSettings->get($strategy->id);
                $enabled = $setting !== null ? (bool) $setting->is_auto_enabled : (bool) $strategy->is_auto_enabled;

                if (! $enabled) {
                    continue;
                }

                $dispatched++;
                foreach ($instruments as $instrument) {
                    RunAutomatedStrategyJob::dispatchSync(
                        $portfolio->id,
                        $strategy->id,
                        $instrument->id,
                        $timeframe
                    );
                }
            }
        }

        $this->info(sprintf(
            'Automation scan completed: %d portfolio(s), %d active strategy run(s), %d watchlist stock(s).',
            $portfolios->count(),
            $dispatched,
            $instruments->count()
        ));

        return self::SUCCESS;
    }
}

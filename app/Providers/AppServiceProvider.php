<?php

namespace App\Providers;

use App\Models\BacktestResult;
use App\Models\Instrument;
use App\Models\LearningAlert;
use App\Models\LearningExperiment;
use App\Models\PaperOrder;
use App\Models\TradeErrorReport;
use App\Models\TradingStrategy;
use App\Policies\BacktestResultPolicy;
use App\Policies\InstrumentPolicy;
use App\Policies\LearningAlertPolicy;
use App\Policies\LearningExperimentPolicy;
use App\Policies\PaperOrderPolicy;
use App\Policies\TradeErrorReportPolicy;
use App\Policies\TradingStrategyPolicy;
use App\Services\Telegram\TelegramNotificationService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Gate::policy(LearningAlert::class, LearningAlertPolicy::class);
        Gate::policy(TradeErrorReport::class, TradeErrorReportPolicy::class);
        Gate::policy(LearningExperiment::class, LearningExperimentPolicy::class);
        Gate::policy(BacktestResult::class, BacktestResultPolicy::class);
        Gate::policy(TradingStrategy::class, TradingStrategyPolicy::class);
        Gate::policy(PaperOrder::class, PaperOrderPolicy::class);
        Gate::policy(Instrument::class, InstrumentPolicy::class);

        $this->configureRateLimiters();

        LearningAlert::created(function (LearningAlert $alert): void {
            if (! (bool) config('telegram.enabled', false)) {
                return;
            }

            $alertId = $alert->id;
            DB::afterCommit(static function () use ($alertId): void {
                $fresh = LearningAlert::query()->find($alertId);
                if ($fresh !== null) {
                    app(TelegramNotificationService::class)->dispatchForLearningAlert($fresh);
                }
            });
        });
    }

    private function configureRateLimiters(): void
    {
        RateLimiter::for('auth-login', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.auth_per_minute', 5);
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute($max)
                ->by($email.'|'.$request->ip())
                ->response(fn () => response('Too many login attempts. Please wait a minute before retrying.', 429));
        });

        RateLimiter::for('auth-register', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.auth_per_minute', 5);

            return Limit::perMinute($max)
                ->by((string) $request->ip())
                ->response(fn () => response('Too many registration attempts. Please try again later.', 429));
        });

        RateLimiter::for('paper-orders', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.orders_per_minute', 30);

            return Limit::perMinute($max)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response('Paper order rate limit exceeded. Slow down order submissions.', 429));
        });

        RateLimiter::for('csv-import', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.csv_import_per_minute', 10);

            return Limit::perMinute($max)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response('CSV import rate limit exceeded. Please wait before uploading again.', 429));
        });

        RateLimiter::for('backtests', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.backtest_per_minute', 15);

            return Limit::perMinute($max)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response('Backtest rate limit exceeded. Please wait before running more backtests.', 429));
        });

        RateLimiter::for('automation', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.automation_per_minute', 15);

            return Limit::perMinute($max)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response('Automation/learning action rate limit exceeded.', 429));
        });

        RateLimiter::for('automation-status', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.automation_status_per_minute', 60);

            return Limit::perMinute($max)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response()->json(['error' => 'Status polling rate limit exceeded.'], 429));
        });

        RateLimiter::for('tradingview-webhook', function (Request $request): Limit {
            $max = (int) config('trading.rate_limits.tradingview_webhook_per_minute', 60);

            return Limit::perMinute($max)
                ->by((string) $request->ip())
                ->response(fn () => response()->json(['error' => 'TradingView webhook rate limit exceeded.'], 429));
        });

        RateLimiter::for('webhooks', function (Request $request): Limit {
            return Limit::perMinute(60)->by((string) $request->ip());
        });

        RateLimiter::for('telegram-webhook', function (Request $request): Limit {
            $max = (int) config('telegram.webhook_rate_limit_per_minute', 60);

            return Limit::perMinute($max)
                ->by((string) $request->ip())
                ->response(fn () => response()->json(['error' => 'Telegram webhook rate limit exceeded.'], 429));
        });
    }
}

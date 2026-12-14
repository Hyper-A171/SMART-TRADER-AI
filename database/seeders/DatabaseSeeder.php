<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\Trading\VirtualPortfolioService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            NseDemoWatchlistSeeder::class,
            TradingStrategySeeder::class,
        ]);

        if (app()->environment(['local', 'testing'])) {
            $demoTrader = User::query()->updateOrCreate(
                ['email' => 'trader@smarttrader.ai'],
                [
                    'name' => 'Demo Paper Trader',
                    'password' => Hash::make('password'),
                    'email_verified_at' => now(),
                ]
            );

            app(VirtualPortfolioService::class)->getOrCreateDefaultPortfolio($demoTrader);
        }
    }
}

<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Get all paper portfolios belonging to the user.
     */
    public function paperPortfolios(): HasMany
    {
        return $this->hasMany(PaperPortfolio::class);
    }

    /**
     * Get the user's active paper portfolio.
     */
    public function activePaperPortfolio(): HasOne
    {
        return $this->hasOne(PaperPortfolio::class)->where('is_active', true);
    }

    public function strategySettings(): HasMany
    {
        return $this->hasMany(UserStrategySetting::class);
    }

    public function demoQuotes(): HasMany
    {
        return $this->hasMany(UserDemoQuote::class);
    }

    public function learningAlerts(): HasMany
    {
        return $this->hasMany(LearningAlert::class);
    }

    public function learningExperiments(): HasMany
    {
        return $this->hasMany(LearningExperiment::class);
    }

    public function backtestResults(): HasMany
    {
        return $this->hasMany(BacktestResult::class);
    }

    public function tradeErrorReports(): HasMany
    {
        return $this->hasMany(TradeErrorReport::class);
    }

    public function telegramLink(): HasOne
    {
        return $this->hasOne(TelegramLink::class);
    }

    public function telegramLinkTokens(): HasMany
    {
        return $this->hasMany(TelegramLinkToken::class);
    }
}

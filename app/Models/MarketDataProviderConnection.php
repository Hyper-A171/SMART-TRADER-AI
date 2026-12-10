<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'provider_code',
    'display_name',
    'auth_mode',
    'is_enabled',
    'connection_status',
    'entitlement_status',
    'encrypted_credentials_json',
    'token_expires_at',
    'last_authenticated_at',
    'last_synced_at',
    'last_quote_at',
    'last_completed_candle_at',
    'api_error_count',
    'rate_limit_remaining',
    'rate_limit_reset_at',
    'websocket_status',
    'last_latency_ms',
    'last_error',
    'updated_by',
])]
#[Hidden(['encrypted_credentials_json'])]
class MarketDataProviderConnection extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'encrypted_credentials_json' => 'encrypted:array',
            'token_expires_at' => 'datetime',
            'last_authenticated_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_quote_at' => 'datetime',
            'last_completed_candle_at' => 'datetime',
            'api_error_count' => 'integer',
            'rate_limit_remaining' => 'integer',
            'rate_limit_reset_at' => 'datetime',
            'last_latency_ms' => 'integer',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isTokenExpired(): bool
    {
        return $this->token_expires_at !== null && $this->token_expires_at->isPast();
    }

    public function isConnectedAndUsable(): bool
    {
        return $this->is_enabled
            && $this->connection_status === 'CONNECTED'
            && ! $this->isTokenExpired();
    }
}

<?php

namespace App\Services\MarketData;

use App\Models\MarketDataProviderConnection;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Enforces personal/private NSE market-data licensing boundaries (OWNER_ONLY default).
 * Never shares personal Upstox Analytics/OAuth token feeds with unrelated users.
 */
class MarketDataAccessService
{
    public function accessMode(): string
    {
        return strtoupper((string) config('trading.market_data.access_mode', 'OWNER_ONLY'));
    }

    public function isOwnerOnly(): bool
    {
        return $this->accessMode() === 'OWNER_ONLY';
    }

    public function isAuthorizedOwner(?User $user, ?MarketDataProviderConnection $connection = null): bool
    {
        if ($user === null) {
            return false;
        }

        if (! $this->isOwnerOnly()) {
            return (bool) config('trading.market_data.commercial_distribution_approved', false) && $user->isAdmin();
        }

        $conn = $connection;
        if ($conn === null && Schema::hasTable('market_data_provider_connections')) {
            $code = strtolower((string) config('trading.market_data.primary_provider', 'upstox'));
            $conn = MarketDataProviderConnection::query()->where('provider_code', $code)->first();
        }

        if ($conn !== null) {
            $ownerId = $conn->owner_user_id ?? $conn->updated_by;
            if ($ownerId !== null) {
                return (int) $user->id === (int) $ownerId;
            }
        }

        return $user->isAdmin();
    }

    public function denialReason(): string
    {
        return 'Genuine NSE market data is restricted to the authorized Analytics/API token owner (OWNER_ONLY licensing). Other users must use isolated DEMO portfolios.';
    }
}

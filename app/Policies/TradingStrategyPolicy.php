<?php

namespace App\Policies;

use App\Models\TradingStrategy;
use App\Models\User;

class TradingStrategyPolicy
{
    public function togglePersonalAuto(User $user, TradingStrategy $strategy): bool
    {
        return ! $strategy->is_experimental && $strategy->status === 'ACTIVE';
    }

    public function manageGlobal(User $user, TradingStrategy $strategy): bool
    {
        return $user->isAdmin()
            || ($strategy->created_by_user_id !== null && $strategy->created_by_user_id === $user->id);
    }
}

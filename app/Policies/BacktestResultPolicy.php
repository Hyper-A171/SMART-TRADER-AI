<?php

namespace App\Policies;

use App\Models\BacktestResult;
use App\Models\User;

class BacktestResultPolicy
{
    public function view(User $user, BacktestResult $backtestResult): bool
    {
        return $backtestResult->user_id !== null && $backtestResult->user_id === $user->id;
    }
}

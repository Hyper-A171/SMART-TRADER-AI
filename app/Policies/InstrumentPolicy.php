<?php

namespace App\Policies;

use App\Models\Instrument;
use App\Models\User;

class InstrumentPolicy
{
    public function manageMarketData(User $user, Instrument $instrument): bool
    {
        return $user->isAdmin();
    }
}

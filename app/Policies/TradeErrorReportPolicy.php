<?php

namespace App\Policies;

use App\Models\TradeErrorReport;
use App\Models\User;

class TradeErrorReportPolicy
{
    public function view(User $user, TradeErrorReport $report): bool
    {
        if ($report->user_id !== null && $report->user_id === $user->id) {
            return true;
        }

        return $report->trade?->portfolio?->user_id === $user->id;
    }
}

<?php

namespace App\Policies;

use App\Models\PaperOrder;
use App\Models\User;

class PaperOrderPolicy
{
    public function cancel(User $user, PaperOrder $order): bool
    {
        return $order->portfolio?->user_id === $user->id;
    }

    public function fillDemo(User $user, PaperOrder $order): bool
    {
        return $order->portfolio?->user_id === $user->id;
    }
}

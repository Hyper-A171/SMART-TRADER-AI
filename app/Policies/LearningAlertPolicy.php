<?php

namespace App\Policies;

use App\Models\LearningAlert;
use App\Models\User;

class LearningAlertPolicy
{
    public function view(User $user, LearningAlert $alert): bool
    {
        return $alert->user_id !== null && $alert->user_id === $user->id;
    }

    public function update(User $user, LearningAlert $alert): bool
    {
        return $alert->user_id !== null && $alert->user_id === $user->id;
    }
}

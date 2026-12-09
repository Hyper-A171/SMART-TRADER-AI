<?php

namespace App\Policies;

use App\Models\LearningExperiment;
use App\Models\User;

class LearningExperimentPolicy
{
    public function view(User $user, LearningExperiment $experiment): bool
    {
        return $user->isAdmin() || ($experiment->user_id !== null && $experiment->user_id === $user->id);
    }

    public function validate(User $user, LearningExperiment $experiment): bool
    {
        return $user->isAdmin() || ($experiment->user_id !== null && $experiment->user_id === $user->id);
    }

    public function promote(User $user, LearningExperiment $experiment): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $strategy = $experiment->strategy;

        return $strategy !== null
            && $strategy->created_by_user_id !== null
            && $strategy->created_by_user_id === $user->id
            && $experiment->user_id === $user->id;
    }
}

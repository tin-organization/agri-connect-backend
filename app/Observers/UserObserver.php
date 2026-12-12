<?php

namespace App\Observers;

use App\Models\User;

class UserObserver
{
    /**
     * Keep `profile_completed_at` in step with the required fields (backend plan §1.3, BE-1.3.3):
     * set when the profile becomes complete (kept if it already was), cleared when it no longer is.
     * Not run by saveQuietly().
     */
    public function saving(User $user): void
    {
        if (! $user->isProfileComplete()) {
            $user->profile_completed_at = null;
        } elseif ($user->profile_completed_at === null) {
            $user->profile_completed_at = now();
        }
    }
}

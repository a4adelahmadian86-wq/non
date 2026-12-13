<?php

namespace App\Services;

use App\Models\User;

class MainAdminAccessPolicy
{
    public function allows(User $user): bool
    {
        if (! config('farast_access.single_admin_mode', false)) {
            return true;
        }

        if ($user->is_blocked) {
            return false;
        }

        $configuredMobile = (string) config('farast_access.main_admin_mobile', '');
        if (
            $configuredMobile !== ''
            && $user->isAdmin()
            && hash_equals($configuredMobile, (string) $user->mobile)
        ) {
            return true;
        }

        // If ADMIN_MOBILE is absent or stale, preserve bootstrap access only
        // when there is exactly one active admin account. Multiple candidates
        // remain fail-closed rather than guessing which legacy admin is primary.
        return $user->isAdmin()
            && User::query()->where('role', User::ROLE_ADMIN)->where('is_blocked', false)->count() === 1;
    }
}

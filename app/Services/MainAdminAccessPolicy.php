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

        if ($user->is_blocked || ! $user->isAdmin()) {
            return false;
        }

        // Reuse the same canonical root identity used by the administration console.
        $masterMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
        $mobile = trim((string) $user->mobile);

        return $masterMobile !== ''
            && $mobile !== ''
            && hash_equals($masterMobile, $mobile);
    }
}

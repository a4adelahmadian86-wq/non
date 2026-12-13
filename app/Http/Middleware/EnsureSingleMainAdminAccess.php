<?php

namespace App\\Http\\Middleware;

use App\\Models\\User;
use Closure;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Auth;
use Symfony\\Component\\HttpFoundation\\Response;

class EnsureSingleMainAdminAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('farast_access.single_admin_mode', false)) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $configuredMobile = (string) config('farast_access.main_admin_mobile', '');
        $isConfiguredMainAdmin = $configuredMobile !== ''
            && $user->isAdmin()
            && hash_equals($configuredMobile, (string) $user->mobile);

        // If ADMIN_MOBILE is not configured, fail closed unless the database
        // contains exactly one active admin account. This avoids granting access
        // to every legacy role=admin account while preserving a safe bootstrap.
        $isSoleActiveAdmin = $configuredMobile === ''
            && $user->isAdmin()
            && ! $user->is_blocked
            && User::query()->where('role', User::ROLE_ADMIN)->where('is_blocked', false)->count() === 1;

        if ($isConfiguredMainAdmin || $isSoleActiveAdmin) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'دسترسی این حساب در مرحله راه‌اندازی فعال نیست.',
            ], 403, ['Cache-Control' => 'no-store']);
        }

        return redirect()
            ->route('login')
            ->with('warning', 'دسترسی این حساب در مرحله راه‌اندازی فعال نیست.');
    }
}

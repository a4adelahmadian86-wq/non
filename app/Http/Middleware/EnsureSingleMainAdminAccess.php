<?php

namespace App\Http\Middleware;

use App\Services\MainAdminAccessPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureSingleMainAdminAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || app(MainAdminAccessPolicy::class)->allows($user)) {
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

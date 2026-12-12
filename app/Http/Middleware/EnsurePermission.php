<?php

namespace App\Http\Middleware;

use App\Services\AuthorizationService;
use App\Services\GovernanceService;
use Closure;
use Illuminate\Http\Request;

class EnsurePermission
{
    public function __construct(private AuthorizationService $authorization)
    {
    }

    public function handle(Request $request, Closure $next, string $permission)
    {
        $user = $request->user();
        $allowed = $this->authorization->allows($user, $permission)
            || ($permission === 'access.manage' && $user && app(GovernanceService::class)->isSenior($user));

        abort_unless($allowed, 403, 'دسترسی به این عملیات برای حساب شما مجاز نیست.');

        return $next($request);
    }
}

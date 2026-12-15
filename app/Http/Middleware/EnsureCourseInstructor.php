<?php

namespace App\\Http\\Middleware;

use App\\Models\\StoreProduct;
use App\\Services\\AuthorizationService;
use Closure;
use Illuminate\\Http\\Request;

class EnsureCourseInstructor
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function handle(Request $request, Closure $next, string $permission = 'courses.manage_assigned')
    {
        $user = $request->user();
        $product = $request->route('product');

        abort_unless($user && $product instanceof StoreProduct && $product->type === 'course', 404);
        abort_unless($this->authorization->allows($user, $permission), 403);
        abort_unless(
            $product->course()
                ->whereHas('instructors', fn ($query) => $query->where('users.id', $user->id))
                ->exists(),
            403,
            'این دوره در محدوده مسئولیت آموزشی شما نیست.'
        );

        return $next($request);
    }
}

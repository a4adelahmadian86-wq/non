<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ReadinessController;

return Application::configure(basePath:dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Register readiness outside the browser web middleware stack.
            Route::get('/ready', ReadinessController::class)->name('health.ready');
        },
    )
    // Explicitly register first-party command classes used by scheduled operations.
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function(Middleware $middleware):void{
        TrimStrings::skipWhen(fn(Request $request):bool=>$request->is('editor/save')&&$request->has('document_model'));
        $middleware->alias(['single.editor'=>App\Http\Middleware\EnsureSingleEditor::class,'admin'=>App\Http\Middleware\AdminOnly::class,'admin.scope'=>App\Http\Middleware\ResolveAdminScope::class,'admin.section'=>App\Http\Middleware\EnsureAdminSection::class,'capability'=>App\Http\Middleware\EnsureCapability::class,'permission'=>App\Http\Middleware\EnsurePermission::class,'resource.permission'=>App\Http\Middleware\EnsureResourcePermission::class,'course.instructor'=>App\Http\Middleware\EnsureCourseInstructor::class]);
        // These server-to-server voice gateway endpoints authenticate every request with
        // a short-lived signed token plus HMAC gateway headers, not browser cookies.
        // Exempt only these signed endpoints from browser CSRF validation.
        $middleware->validateCsrfTokens(except: [
            'editor/voice/stream-config',
            'editor/voice/provider-config',
            'editor/voice/stream-usage',
        ]);
        // دامنه‌ی کنسول مدیریت برای همه مسیرهای /admin حل می‌شود (معماری داشبورد واحد + Scope).
        $middleware->web(append: [App\Http\Middleware\EnsureActiveAccount::class, App\Http\Middleware\EnsureSingleMainAdminAccess::class, App\Http\Middleware\ResolveAdminScope::class, App\Http\Middleware\TrackAuthenticatedSession::class, App\Http\Middleware\RequireTwoFactorChallenge::class]);
        $middleware->append(App\Http\Middleware\EnsurePrivateStorageDisk::class);
        // The middleware checks its cached configuration after the application is bootstrapped.
        // Run first so even failures in later global middleware receive a trace ID.
        $middleware->prepend(App\Http\Middleware\FarastObservability::class);
    })
    ->withExceptions(function(Exceptions $exceptions):void{
        $exceptions->shouldRenderJsonWhen(fn($request)=>$request->is('api/*')||$request->expectsJson());
        $exceptions->context(fn()=>['farast_request_id'=>request()?->header('X-Request-Id'),'farast_correlation_id'=>request()?->header('X-Correlation-Id')]);
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response) {
            $request = request();
            $requestId = $request?->attributes->get('farast.request_id');
            $correlationId = $request?->attributes->get('farast.correlation_id');

            if (is_string($requestId) && $requestId !== '') {
                $response->headers->set('X-Request-Id', $requestId);
            }
            if (is_string($correlationId) && $correlationId !== '') {
                $response->headers->set('X-Correlation-Id', $correlationId);
            }

            return $response;
        });
        $exceptions->render(function (\Throwable $exception, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            // Preserve Laravel's normal HTTP, validation, authorization, and
            // authentication responses. The branded 500 page is only for
            // unexpected server exceptions; otherwise 403/404/419/422/429
            // responses are incorrectly converted into HTTP 500.
            if (
                $exception instanceof \Illuminate\Validation\ValidationException
                || $exception instanceof \Illuminate\Auth\AuthenticationException
                || $exception instanceof \Illuminate\Auth\Access\AuthorizationException
                || $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    && $exception->getStatusCode() !== 500)
            ) {
                return null;
            }

            return response()->view('errors.500', ['requestId' => $request->header('X-Request-Id')], 500);
        });
    })->create();
<?php

use App\Support\ApiError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Cloudflare Tunnel -> Nginx on this host: trust forwarding headers only from the local
        // proxy, so https links, secure cookies and client IPs are right and LAN clients cannot spoof them.
        $middleware->trustProxies(
            at: array_values(array_filter(array_map('trim', explode(',', (string) (env('TRUSTED_PROXIES') ?: '127.0.0.1,::1'))))),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT,
        );
        $middleware->web(append: [\App\Http\Middleware\HandleInertiaRequests::class]);
        $middleware->append(\App\Http\Middleware\ApiSecurityHeaders::class);
        $middleware->alias([
            'admin.mfa' => \App\Http\Middleware\AdminMfa::class,
            'admin.can' => \App\Http\Middleware\RequireAdminPermission::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $r) => $r->is('admin', 'admin/*') ? route('admin.login') : route('portal.login'));
        $middleware->redirectUsersTo(fn (Request $r) => $r->is('admin', 'admin/*') ? '/admin' : '/');
        $middleware->validateCsrfTokens(except: ['api/v1/webhooks/*', 'api/webhooks/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['password', 'password_confirmation', 'code', 'id_number']);
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'portal-api/*') || ($request->expectsJson() && ! $request->header('X-Inertia')));

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*', 'portal-api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Check the highlighted fields.', 'details' => ['fields' => $e->errors()]]], 422);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*', 'portal-api/*')) {
                return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in to continue.']], 401);
            }
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*', 'portal-api/*')) {
                return response()->json(['error' => ['code' => 'rate_limited', 'message' => 'Too many requests. Slow down and try again.', 'details' => ['retry_after_seconds' => (int) ($e->getHeaders()['Retry-After'] ?? 60)]]], 429, $e->getHeaders());
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*', 'portal-api/*')) {
                return response()->json(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404);
            }
        });
        $exceptions->render(function (ApiError $e, Request $request) {
            if ($request->header('X-Inertia') || (! $request->is('api/*', 'portal-api/*') && ! $request->expectsJson())) {
                return back()->withErrors(['error' => $e->getMessage()] + array_map(fn ($m) => is_array($m) ? $m[0] : $m, $e->details['fields'] ?? []));
            }

            return $e->toJsonResponse();
        });
        // Last resort for the API: keep the documented error envelope and never leak internals.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*', 'portal-api/*') || $e instanceof ApiError) {
                return null;
            }
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $status = $e->getStatusCode();

                return response()->json(['error' => ['code' => $status === 403 ? 'forbidden' : 'http_'.$status, 'message' => $status === 403 ? 'You do not have access to this.' : ($e->getMessage() ?: 'Request failed.')]], $status, $e->getHeaders());
            }
            if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return response()->json(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404);
            }
            if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                return response()->json(['error' => ['code' => 'forbidden', 'message' => 'You do not have access to this.']], 403);
            }

            return response()->json(['error' => ['code' => 'server_error', 'message' => 'Something went wrong on our side. Please try again in a moment.']], 500);
        });
    })->create();

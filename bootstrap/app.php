<?php

use App\Http\Middleware\ApiLogMiddleware;
use App\Http\Middleware\ApiTokenIPMiddleware;
use App\Http\Middleware\DeprecatedApiRoute;
use App\Http\Middleware\FormAccessMiddleware;
use App\Http\Middleware\RemoveServerHeaders;
use App\Http\Middleware\RequireApiTokenAbility;
use App\Http\Middleware\VerifySsoSession;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Proxy addresses are loaded at request time from config/trustedproxy.php.
        // With no TRUSTED_PROXIES value, forwarded client information is ignored.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PREFIX);

        // Reject requests whose Host header is not one we serve. Opt-in: an
        // empty TRUSTED_HOSTS leaves the check off rather than risking a
        // deployment that cannot answer on its own hostname.
        // Resolve configuration when the middleware handles a request; the
        // config repository is not bound yet while bootstrap/app.php is built.
        $middleware->trustHosts(
            at: fn (): array => config('app.trusted_hosts', []),
            subdomains: false
        );

        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            ApiTokenIPMiddleware::class,
        );

        // Web middleware
        $middleware->web(append: [
            FormAccessMiddleware::class,
            RemoveServerHeaders::class,
            VerifySsoSession::class,
        ]);

        // API middleware
        $middleware->alias([
            'api.deprecated' => DeprecatedApiRoute::class,
            'api.token.ip' => ApiTokenIPMiddleware::class,
            'api.ability' => RequireApiTokenAbility::class,
        ]);

        // Add API log middleware to the API group
        $middleware->api(append: [
            ApiLogMiddleware::class,
            RemoveServerHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Handle DecryptException on 2FA routes — stale sessions after APP_KEY change
        $exceptions->renderable(function (DecryptException $e, Request $request) {
            if ($request->is('two-factor-challenge*')) {
                return redirect()->route('login')->with('status', 'Your session has expired. Please log in again.');
            }
        });

        // API-specific exception handling
        $exceptions->renderable(function (Throwable $e, Request $request) {
            // Only apply to API requests
            if (! $request->is('api/*')) {
                return null;
            }

            // Handle common exceptions with appropriate status codes and messages
            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'message' => 'Unauthenticated',
                ], 401);
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => $e->validator->errors()->toArray(),
                ], 422);
            }

            if ($e instanceof ModelNotFoundException) {
                return response()->json([
                    'message' => 'Resource not found',
                ], 404);
            }

            if ($e instanceof NotFoundHttpException) {
                return response()->json([
                    'message' => 'Endpoint not found',
                ], 404);
            }

            if ($e instanceof AccessDeniedHttpException) {
                return response()->json([
                    'message' => 'Access denied',
                ], 403);
            }

            if ($e instanceof HttpExceptionInterface) {
                return response()->json(['message' => $e->getMessage() ?: 'Request failed'], $e->getStatusCode(), $e->getHeaders());
            }

            // For all other exceptions in production, return generic message
            if (! config('app.debug')) {
                return response()->json([
                    'message' => 'Server error',
                ], 500);
            }

            // In debug mode, include the exception details
            return response()->json([
                'message' => 'Server error',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        });
    })->create();

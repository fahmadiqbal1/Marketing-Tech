<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function () {
            // Agent System routes (/agent/*) — formerly loaded by the now-removed
            // AgentSystemServiceProvider. Live API: GET /agent, POST /agent/workflows, etc.
            Route::middleware('web')->group(base_path('routes/agent.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        $middleware->throttleApi('60,1');

        // Custom careers-domain (CNAME) routing — must run BEFORE routing so it can
        // rewrite a matching-Host request onto the internal careers routes. No-op
        // (one cached lookup) for every non-careers Host.
        $middleware->prepend(\App\Http\Middleware\ResolveCareersDomain::class);

        // Baseline security headers (CSP, HSTS, X-Frame-Options, …) on every response.
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Route middleware aliases.
        $middleware->alias([
            'feature'         => \App\Http\Middleware\RequiresFeature::class,
            'careers-domain'  => \App\Http\Middleware\EnsureCareersDomain::class,
            'tenant-admin'    => \App\Http\Middleware\IsTenantAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, Request $request) {
            if ($request->is('api/*') || $request->wantsJson()) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors'  => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*') || $request->wantsJson()) {
                return response()->json(['message' => 'Resource not found'], 404);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, Request $request) {
            if ($request->is('api/*') || $request->wantsJson()) {
                return response()->json(['message' => $e->getMessage() ?: 'HTTP error'], $e->getStatusCode());
            }
        });

        $exceptions->reportable(function (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error($e->getMessage(), [
                'exception' => get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
        });
    })
    ->create();

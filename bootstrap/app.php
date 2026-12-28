<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(\App\Http\Middleware\StoreDomain::class);
        $middleware->web(append: [
            \App\Http\Middleware\RestrictDepartmentRole::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $offlineSync = fn (\Illuminate\Http\Request $request) => $request->routeIs('app.sales.pos.offline-sync.*');
        $exceptions->dontFlash(['device_secret', 'sync_secret']);
        $exceptions->shouldRenderJsonWhen(fn ($request) => $offlineSync($request) || $request->expectsJson());
        $exceptions->report(function (\Throwable $exception) use ($offlineSync) {
            if ($offlineSync(request())) {
                if (! $exception instanceof \App\Services\PosSyncException) {
                    \Illuminate\Support\Facades\Log::error('Offline POS request failed unexpectedly.');
                }

                return false;
            }
        });
        $exceptions->respond(function ($response, $exception, $request) use ($offlineSync) {
            if ($offlineSync($request)) {
                if ($response->getStatusCode() >= 500) {
                    $response = response()->json(['message' => 'Offline POS could not process the request.'], $response->getStatusCode());
                }
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });
        // The login page is a normal page. When a click inside the app finds the session gone,
        // send the browser there with a full page load instead of showing it inside a pop-up.
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, \Illuminate\Http\Request $request) {
            return $request->header('X-Inertia') && ! $request->routeIs('app.sales.pos.offline-sync.*') ? \Inertia\Inertia::location(url('/')) : null;
        });
        // Laravel wraps TokenMismatchException in an HTTP exception before render callbacks.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) use ($offlineSync) {
            if ($e->getStatusCode() !== 419 || $offlineSync($request)) {
                return null;
            }
            if ($request->header('X-Inertia')) {
                return \Inertia\Inertia::location(url('/'));
            }
            if ($request->isMethod('post') && $request->is('login') && !$request->expectsJson()) {
                return redirect()->route('login.form', ['browser' => 1, 'expired' => 1], 303);
            }
            return null;
        });
    })->create();

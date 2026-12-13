<?php

use App\Exceptions\HttpError;
use App\Http\Middleware\JsonBody;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        using: function () {
            // Tanpa sesi/cookie Laravel: API memakai cookie "sid" sendiri + header X-Requested-With.
            Route::prefix('api')->group(base_path('routes/api.php'));
            Route::group([], base_path('routes/web.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'json.body' => JsonBody::class,
            'admin' => RequireAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(HttpError::class);
        $exceptions->render(function (Throwable $e, Request $request) {
            $isApi = $request->is('api', 'api/*');
            if ($e instanceof HttpError) {
                return response()->json(['error' => $e->getMessage()], $e->status);
            }
            if (! $isApi) {
                return null; // halaman biasa: tampilan galat bawaan Laravel
            }
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                if (in_array($status, [404, 405], true)) {
                    return response()->json(['error' => 'Endpoint tidak ditemukan.'], 404);
                }
                if ($status === 413) {
                    return response()->json(['error' => 'Data terlalu besar.'], 413);
                }
            }

            return response()->json(['error' => 'Terjadi kesalahan di server. Coba lagi.'], 500);
        });
    })->create();

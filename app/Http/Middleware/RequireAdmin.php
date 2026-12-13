<?php

namespace App\Http\Middleware;

use App\Exceptions\HttpError;
use App\Services\AdminAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Wajib login + header X-Requested-With: fetch untuk semua aksi tulis (perlindungan CSRF). */
class RequireAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && $request->headers->get('X-Requested-With') !== 'fetch') {
            throw new HttpError(403, 'Permintaan ditolak.');
        }
        $session = AdminAuth::sessionFromRequest($request);
        if (! $session) {
            throw new HttpError(401, 'Sesi berakhir. Silakan masuk kembali.');
        }
        $request->attributes->set('admin', $session);

        return $next($request);
    }
}

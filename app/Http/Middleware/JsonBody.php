<?php

namespace App\Http\Middleware;

use App\Exceptions\HttpError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membaca body JSON dengan batas ukuran (seperti express.json({ limit })).
 * Pemakaian: ->middleware('json.body:20') untuk 20 KB.
 */
class JsonBody
{
    public function handle(Request $request, Closure $next, string $limitKb = '20'): Response
    {
        $body = [];
        $type = strtolower((string) $request->headers->get('Content-Type'));
        if (str_contains($type, 'json')) {
            $raw = $request->getContent();
            if (strlen($raw) > (int) $limitKb * 1024) {
                throw new HttpError(413, 'Data terlalu besar.');
            }
            if (trim($raw) !== '') {
                $data = json_decode($raw, true, 64);
                if (! is_array($data)) {
                    throw new HttpError(400, 'Format data tidak valid.');
                }
                $body = $data;
            }
        }
        $request->attributes->set('body', $body);

        return $next($request);
    }
}

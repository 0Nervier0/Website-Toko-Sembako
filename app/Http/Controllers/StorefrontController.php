<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Halaman website (toko + Panel admin) dan foto yang diunggah. */
class StorefrontController extends Controller
{
    public function index(): Response
    {
        return response(file_get_contents(resource_path('shop/index.html')), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /** Halaman yang sama, tapi langsung membuka Panel admin. Tidak diindeks mesin pencari. */
    public function admin(): Response
    {
        $html = file_get_contents(resource_path('shop/index.html'));
        $html = str_replace('</head>', "  <meta name=\"toko-admin\" content=\"1\">\n  <meta name=\"robots\" content=\"noindex, nofollow\">\n</head>", $html);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function upload(string $file): BinaryFileResponse
    {
        $path = rtrim((string) config('toko.uploads_path'), '/\\').DIRECTORY_SEPARATOR.$file;
        abort_unless(is_file($path), 404);
        $type = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($file, PATHINFO_EXTENSION)];

        return response()->file($path, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=2592000, immutable',
        ]);
    }
}

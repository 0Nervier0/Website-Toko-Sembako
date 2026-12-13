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

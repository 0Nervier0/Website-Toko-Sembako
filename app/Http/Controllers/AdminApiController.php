<?php

namespace App\Http\Controllers;

use App\Exceptions\HttpError;
use App\Services\AdminAuth;
use App\Services\Catalog;
use App\Services\Orders;
use App\Services\StockIn;
use App\Support\Time;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;

/** API Panel admin (satu akun owner). */
class AdminApiController extends Controller
{
    private function body(Request $request): array
    {
        return $request->attributes->get('body', []);
    }

    private function withSessionCookie(Request $request, JsonResponse $response, string $token, int $maxAgeSec): JsonResponse
    {
        $mode = (string) config('toko.cookie_secure');
        $secure = $mode === 'true' || ($mode === 'auto' && $request->secure());
        $expire = $maxAgeSec > 0 ? time() + $maxAgeSec : 1;
        $response->headers->setCookie(Cookie::create('sid', $token, $expire, '/', null, $secure, true, true, Cookie::SAMESITE_STRICT));

        return $response;
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['authenticated' => (bool) AdminAuth::sessionFromRequest($request)]);
    }

    public function login(Request $request): JsonResponse
    {
        $key = 'login:'.$request->ip();
        $max = (int) config('toko.limits.login');
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new HttpError(429, 'Terlalu banyak percobaan masuk. Coba lagi dalam 15 menit.');
        }
        $pw = $this->body($request)['password'] ?? '';
        $pw = is_string($pw) ? $pw : '';
        $admin = DB::table('admins')->where('username', AdminAuth::USERNAME)->first(['id', 'password_hash']);
        $ok = $admin && mb_strlen($pw, 'UTF-8') <= 200 && AdminAuth::verifyPassword($pw, $admin->password_hash);
        if (! $ok) {
            RateLimiter::hit($key, 15 * 60);
            usleep(max(0, (int) config('toko.login_delay_ms')) * 1000);
            throw new HttpError(401, 'Kata sandi salah.');
        }
        RateLimiter::clear($key);
        $hours = (int) config('toko.session_hours');
        ['token' => $token] = AdminAuth::createSession((int) $admin->id, $hours);

        return $this->withSessionCookie($request, response()->json(['authenticated' => true]), $token, $hours * 3600);
    }

    public function logout(Request $request): JsonResponse
    {
        DB::table('admin_sessions')->where('token_hash', $request->attributes->get('admin')->token_hash)->delete();

        return $this->withSessionCookie($request, response()->json(['ok' => true]), '', 0);
    }

    public function orders(): JsonResponse
    {
        return response()->json(['orders' => Orders::listOrders(500)]);
    }

    public function updateOrder(Request $request, string $id): JsonResponse
    {
        return response()->json(['order' => Orders::changeStatus($id, $this->body($request)['status'] ?? null, Time::now())]);
    }

    public function createSale(Request $request): JsonResponse
    {
        return response()->json(['order' => Orders::createSale($this->body($request), Time::now())], 201);
    }

    public function stockIn(): JsonResponse
    {
        return response()->json(['entries' => StockIn::recent()]);
    }

    public function saveStockIn(Request $request): JsonResponse
    {
        return response()->json(StockIn::save($this->body($request), Time::now()), 201);
    }

    public function registerBarcode(Request $request): JsonResponse
    {
        return response()->json(['product' => Catalog::registerBarcode($this->body($request), Time::now())]);
    }

    public function createProduct(Request $request): JsonResponse
    {
        return response()->json(['product' => Catalog::createProduct($this->body($request), Time::now())], 201);
    }

    public function updateProduct(Request $request, string $id): JsonResponse
    {
        return response()->json(['product' => Catalog::updateProduct($id, $this->body($request), Time::now())]);
    }

    public function deleteProduct(string $id): JsonResponse
    {
        Catalog::deleteProduct($id);

        return response()->json(['ok' => true]);
    }

    public function addCategory(Request $request): JsonResponse
    {
        return response()->json(['categories' => Catalog::addCategory($this->body($request))], 201);
    }

    public function renameCategory(Request $request): JsonResponse
    {
        return response()->json(['categories' => Catalog::renameCategory($this->body($request)), 'products' => Catalog::listProducts()]);
    }

    public function deleteCategory(string $name): JsonResponse
    {
        return response()->json(['categories' => Catalog::deleteCategory($name)]);
    }

    public function addProfilePhoto(Request $request): JsonResponse
    {
        return response()->json(['photos' => Catalog::addProfilePhoto($this->body($request))], 201);
    }

    public function removeProfilePhoto(string $file): JsonResponse
    {
        return response()->json(['photos' => Catalog::removeProfilePhoto($file)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        return response()->json(['shop' => Catalog::updateSettings($this->body($request))]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $session = $request->attributes->get('admin');
        $admin = DB::table('admins')->where('id', $session->admin_id)->first(['id', 'password_hash']);
        $current = $body['current'] ?? null;
        if (! is_string($current) || ! AdminAuth::verifyPassword($current, $admin->password_hash)) {
            throw new HttpError(400, 'Kata sandi saat ini salah.');
        }
        AdminAuth::validatePassword($body['next'] ?? null);
        DB::transaction(function () use ($admin, $body, $session) {
            DB::table('admins')->where('id', $admin->id)->update(['password_hash' => AdminAuth::hashPassword($body['next'])]);
            DB::table('admin_sessions')->where('admin_id', $admin->id)->where('token_hash', '!=', $session->token_hash)->delete();
        });

        return response()->json(['ok' => true]);
    }
}

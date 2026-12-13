<?php

namespace App\Http\Controllers;

use App\Exceptions\HttpError;
use App\Services\Catalog;
use App\Services\Orders;
use App\Support\Time;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** API publik untuk pembeli. */
class ShopApiController extends Controller
{
    public function health(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }

    public function shop(): JsonResponse
    {
        return response()->json(Catalog::shopPayload());
    }

    public function createOrder(Request $request): JsonResponse
    {
        if (RateLimiter::hit('order:'.$request->ip(), 3600) > (int) config('toko.limits.order')) {
            throw new HttpError(429, 'Terlalu banyak pesanan dari perangkat ini. Coba lagi nanti atau hubungi warung lewat WhatsApp.');
        }

        return response()->json(Orders::createOrder($request->attributes->get('body'), Time::now()), 201);
    }

    public function orderStatus(Request $request): JsonResponse
    {
        if (RateLimiter::hit('status:'.$request->ip(), 3600) > (int) config('toko.limits.status')) {
            throw new HttpError(429, 'Terlalu banyak pengecekan. Coba lagi nanti.');
        }
        $body = $request->attributes->get('body');

        return response()->json(['order' => Orders::publicStatus($body['orderId'] ?? null, $body['phone'] ?? null)]);
    }
}

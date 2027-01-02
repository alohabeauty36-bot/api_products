<?php

namespace App\Http\Controllers;

use App\Services\Store;
use App\Services\StoreSlug;
use App\Services\StoreWeb;
use App\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Đăng nhập và tài khoản của người mua trên website (docs/WEBSITE.md). Xem hàng, đặt đơn dùng chung StoreController. */
class StoreWebController
{
    public function show(): JsonResponse
    {
        Store::open();

        return response()->json(['google_client_id' => Store::config()['google_client_id']]);
    }

    /** Địa chỉ cũ của sản phẩm, danh mục, bài viết, để web chuyển sang địa chỉ đang dùng. */
    public function moved(): JsonResponse
    {
        Store::open();

        return response()->json(['items' => StoreSlug::moved()]);
    }

    public function login(Request $request): JsonResponse
    {
        Store::open();

        return response()->json(StoreWeb::login($request->validate(['credential' => 'required|string|max:5000'])['credential']));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(StoreWeb::me(StoreWeb::account($request->bearerToken())));
    }

    public function logout(Request $request): JsonResponse
    {
        StoreWeb::logout(StoreWeb::account($request->bearerToken()));

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        StoreWeb::delete(StoreWeb::account($request->bearerToken()));

        return response()->json(['ok' => true]);
    }

    public function claim(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20', 'claim' => 'required|string|max:64']);
        StoreWeb::claim(StoreWeb::account($request->bearerToken()), $data['code'], $data['claim']);

        return response()->json(['ok' => true]);
    }

    /** Mini App gọi, bằng phiên Zalo. */
    public function linkCode(Request $request): JsonResponse
    {
        if (StoreWeb::isToken($request->bearerToken())) {
            throw ApiException::invalid('Mã nối tài khoản lấy trong Mini App trên Zalo.');
        }

        return response()->json(StoreWeb::linkCode(Store::buyer($request->bearerToken())));
    }

    public function link(Request $request): JsonResponse
    {
        ['code' => $code] = $request->validate(['code' => 'required|string|max:20'], [], ['code' => 'mã nối tài khoản']);

        return response()->json(StoreWeb::me(StoreWeb::link(StoreWeb::account($request->bearerToken()), $code)));
    }
}

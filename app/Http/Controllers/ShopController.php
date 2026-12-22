<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * App khai shop trước mỗi lượt đăng. Máy chủ giữ danh sách shop của tài khoản và chỉ cho đăng trên số shop của gói,
 * nên sửa app hay xóa dữ liệu trên máy cũng không đăng được thêm shop.
 */
class ShopController
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => 'nullable|string|max:100',
        ]);
        /** @var Account $account */
        $account = $request->attributes->get('account');
        $device = $request->attributes->get('token')->device;

        $shops = DB::transaction(function () use ($account, $data, $device) {
            // Khóa dòng tài khoản: hai máy khai shop mới cùng lúc không lách được giới hạn
            Account::query()->whereKey($account->id)->lockForUpdate()->first();
            $shop = $account->shops()->where('shop_key', $data['key'])->first();
            $max = $account->max_shops;
            if (! $shop && $max !== null && $account->shops()->count() >= $max) {
                throw self::limit($account, $max);
            }
            $shop ??= $account->shops()->make(['shop_key' => $data['key'], 'first_seen' => now()]);
            $shop->fill(['last_seen' => now(), 'device_id' => $device?->id]
                + (($data['name'] ?? '') === '' ? [] : ['name' => mb_substr($data['name'], 0, 100)]))->save();

            return $account->shops()->get();
        });
        $max = $account->max_shops;
        // Gói bị hạ số shop: các shop dùng trước được giữ, shop dùng sau bị chặn tới khi bạn xóa bớt
        if ($max !== null && $shops->search(fn (Shop $s) => $s->shop_key === $data['key']) >= $max) {
            throw self::limit($account, $max);
        }

        return response()->json(['shop' => $shops->firstWhere('shop_key', $data['key'])->toApi(),
            'used' => $shops->count(), 'max_shops' => $max]);
    }

    private static function limit(Account $account, int $max): ApiException
    {
        $names = $account->shops()->limit($max)->get()->map(fn (Shop $s) => $s->name ?: "mã {$s->shop_key}")->implode(', ');

        return new ApiException(409, 'SHOP_LIMIT', "Gói {$account->plan()['name']} đăng được trên $max shop, tài khoản đã dùng: $names. "
            .'Liên hệ '.Setting::contact().' để đổi shop hoặc nâng gói.', ['max_shops' => $max]);
    }
}

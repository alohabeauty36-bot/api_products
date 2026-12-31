<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\StoreController as PublicStore;
use App\Models\Setting;
use App\Models\StoreOrder;
use App\Services\StoreTestData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Xóa hẳn đơn đặt thử và mọi thứ sinh ra từ đó. Chủ tự chọn từng người đặt thử; chỉ chủ gọi được. */
class TestDataController
{
    private const PER_PAGE = 50;

    /** Bản sao lưu phải tải trong bấy nhiêu giờ gần đây mới cho xóa, để chọn nhầm khách thật còn lấy lại được. */
    private const BACKUP_HOURS = 24;

    /** Người đã đặt hàng, ai đặt gần nhất đứng trước. status: bank là người có tiền chuyển khoản thật về ngân hàng. */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $page = StoreTestData::buyers((string) $request->query('status'), $q)->toBase()->paginate(self::PER_PAGE);
        $last = StoreOrder::query()->findMany(collect($page->items())->pluck('last_id'))->keyBy('id');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => StoreTestData::count('', $q), 'bank' => StoreTestData::count('bank', $q)], 'backup_ready' => self::backupReady(), 'max' => StoreTestData::MAX,
            'items' => collect($page->items())->map(function ($b) use ($last) {
                $order = $last[$b->last_id];

                return ['buyer' => $b->buyer, 'name' => $order->erase_at ? StoreOrder::ERASED : (string) $order->name, 'phone' => $order->erase_at ? '' : (string) $order->phone,
                    'orders' => (int) $b->orders, 'paid' => (int) $b->paid, 'bank' => (int) $b->bank, 'last_code' => $order->code,
                    'first_at' => Carbon::parse($b->first_at)->toIso8601String(), 'last_at' => $order->created_at->toIso8601String()];
            })->all()]);
    }

    /** orders: tổng số đơn người bấm đang thấy. Khác số đang có thì dừng, vì vừa có đơn mới chưa ai xem. */
    public function delete(Request $request): JsonResponse
    {
        $data = $request->validate(['buyers' => 'required|array|min:1|max:'.StoreTestData::MAX, 'buyers.*' => 'required|string|distinct|max:64', 'orders' => 'required|integer|min:1',
            'restock' => 'required|boolean', 'password' => 'required|string|max:200', 'otp' => 'nullable|string|max:20'],
            ['buyers.max' => 'Mỗi lần xóa tối đa '.StoreTestData::MAX.' người. Bỏ bớt rồi xóa làm nhiều lần.'],
            ['buyers' => 'người đặt thử', 'orders' => 'số đơn', 'restock' => 'lựa chọn tồn kho', 'password' => 'mật khẩu đăng nhập']);
        SessionController::confirmPassword($request, $data['password'], (string) ($data['otp'] ?? ''));
        if (! self::backupReady()) {
            throw new ApiException(409, 'BACKUP_NEEDED', 'Chưa có bản sao lưu trong '.self::BACKUP_HOURS.' giờ qua. Sang tab Sao lưu tải một bản, rồi quay lại xóa.');
        }
        $result = StoreTestData::delete($data['buyers'], (int) $data['orders'], (bool) $data['restock'], (string) $request->attributes->get('account')->username);
        Cache::forget('store-sold-all');
        Cache::forget('store-sold-'.PublicStore::BEST_SELLER_DAYS);

        return response()->json($result);
    }

    private static function backupReady(): bool
    {
        $at = Setting::all()['backup_at'];

        return $at !== '' && Carbon::parse($at)->isAfter(now()->subHours(self::BACKUP_HOURS));
    }
}

<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreAccount;
use App\Models\StoreCoupon;
use App\Models\StoreOrder;
use App\Models\StoreReview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Xóa dữ liệu người mua lẻ khi khách yêu cầu, theo mục Quyền của bạn trong chính sách bảo mật của Mini App.
 * Xóa ngay: tài khoản Zalo, tài khoản web, điểm, đánh giá, quà cảm ơn, mã giới thiệu, lịch sử nhắn tin, ghi chú, và người nhận ở đơn không thành. Đơn đã bán phải giữ người nhận đủ KEEP_YEARS nên ẩn đi,
 * tới hạn thì tự xóa. Mã đơn, sản phẩm, số tiền giữ lại cho kế toán, thuế vì không còn gắn với ai.
 */
class StoreErasure
{
    /** Khớp với luuDon trong src/features/store/policies.ts bên zalo-app-mini. */
    public const KEEP_YEARS = 3;

    /** @return array{orders: int, held: int, held_until: ?string} */
    public static function request(string $buyer, string $by): array
    {
        return DB::transaction(function () use ($buyer, $by) {
            $orders = StoreOrder::query()->where('buyer', $buyer)->orderBy('id')->lockForUpdate()->get();
            if ($orders->isEmpty()) {
                throw ApiException::notFound('Không còn dữ liệu của khách này. Tải lại trang để xem.');
            }
            // Còn phải giao, thu hoặc trả tiền thì còn cần liên hệ khách
            $open = $orders->filter(fn ($o) => $o->status === 'canceled' ? $o->payment === 'paid' : $o->status !== 'done' || $o->payment === 'unpaid');
            if ($open->isNotEmpty()) {
                throw ApiException::invalid('Khách còn đơn chưa xong: '.$open->take(5)->pluck('code')->implode(', ')
                    .'. Giao xong và thu tiền, hoặc hủy đơn và hoàn tiền, rồi xóa lại.');
            }
            $alias = 'xoa-'.Str::random(24);        // không suy ngược ra tài khoản Zalo; khách mua lại thì là khách mới
            $held = [];
            foreach ($orders as $order) {
                // Hủy trước khi giao và chưa thu tiền thì chưa có giao dịch nào để giữ
                $sold = $order->done_at || $order->paid_at || $order->payment !== 'unpaid';
                $until = $sold ? $order->created_at->copy()->addYears(self::KEEP_YEARS) : now();
                $order->fill(['buyer' => $alias, 'note' => '', 'staff_note' => null, 'phone_key' => null, 'erase_at' => $until]);
                $order->log($by, 'Xóa dữ liệu khách theo yêu cầu'.($until->isFuture() ? ', người nhận giữ tới '.$until->format('d/m/Y').' theo luật' : ''));
                if ($until->isFuture()) {
                    $held[] = $until;
                    $order->save();
                } else {
                    self::wipe($order);
                }
            }

            StoreReview::query()->where('buyer', $buyer)->delete();
            StoreCoupon::query()->where('buyer', $buyer)->delete();
            DB::table('store_referrals')->where('buyer', $buyer)->delete();
            StoreAccount::query()->where('buyer', $buyer)->delete();        // tài khoản web, đăng nhập lại thì là khách mới
            DB::table('store_contacts')->where('buyer', $buyer)->delete();
            StoreOrder::query()->where('referrer', $buyer)->update(['referrer' => null]);       // bạn bè vẫn giữ điểm của họ

            return ['orders' => $orders->count(), 'held' => count($held), 'held_until' => $held ? max($held)->toIso8601String() : null];
        }, 3);
    }

    /** Đơn đã hết hạn giữ thì xóa nốt người nhận. Hosting có thể không đặt Cron Job nên chạy ké các lượt gọi khác, mỗi giờ một lần. */
    public static function runDue(): void
    {
        if (! Cache::add('store-erase', 1, 3600)) {
            return;
        }
        $due = fn () => StoreOrder::query()->where('erase_at', '<=', now())->whereNull('erased_at');
        foreach ($due()->orderBy('id')->limit(200)->pluck('id') as $id) {
            DB::transaction(function () use ($due, $id) {
                if ($order = $due()->lockForUpdate()->find($id)) {
                    $order->log('Tự động', 'Hết hạn giữ, đã xóa thông tin người nhận');
                    self::wipe($order);
                }
            }, 3);
        }
    }

    private static function wipe(StoreOrder $order): void
    {
        $order->fill(['name' => '', 'phone' => '', 'address' => '', 'note' => '', 'staff_note' => null, 'zalo_order_id' => '',
            'tracking_code' => '', 'cancel_reason' => '', 'erased_at' => now()])->save();
        // Lý do hủy do nhân viên gõ, nội dung chuyển khoản do ngân hàng gửi: cả hai có thể có tên khách
        DB::table('store_order_events')->where('order_id', $order->id)->where('text', 'like', '%Lý do: %')->update(['text' => DB::raw("substring_index(text, '. Lý do: ', 1)")]);
        DB::table('payments')->where('store_order_id', $order->id)->update(['content' => $order->code]);
    }
}

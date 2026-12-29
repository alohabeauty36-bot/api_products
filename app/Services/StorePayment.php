<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\StoreOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/** Tiền chuyển khoản của đơn bán lẻ do SePay báo về. Đúng mã DH và đúng số tiền thì đơn tự thành đã thu tiền; còn lại chờ xử lý tay. */
class StorePayment
{
    /** Mã đơn trong nội dung chuyển khoản, '' = không có. */
    public static function orderCode(string $content): string
    {
        return preg_match('/(?<![A-Za-z0-9])DH\s*0*(\d{1,15})(?!\d)/i', $content, $m) ? "DH$m[1]" : '';
    }

    /** Mã đơn của các khoản đã về nhưng chưa khớp, còn chờ xử lý tay. */
    public static function unmatchedCodes(): array
    {
        return DB::table('payments')->where('status', 'unmatched')->where('content', 'like', '%DH%')->pluck('content')
            ->map(self::orderCode(...))->filter()->unique()->values()->all();
    }

    /** @return array{status: string, note: string} */
    public static function receive(string $ref, int $amount, string $content, string $bankRef, string $paidAt): array
    {
        $duplicate = ['status' => 'duplicate', 'note' => 'Giao dịch đã nhận trước đó'];
        if (DB::table('payments')->where(['provider' => 'sepay', 'provider_ref' => $ref])->exists()) {
            return $duplicate;
        }
        $at = rescue(fn () => Carbon::parse($paidAt ?: 'now', config('app.timezone')), now(), false);
        try {
            [$order, $note, $fresh] = DB::transaction(function () use ($ref, $amount, $content, $bankRef, $at) {
                $order = StoreOrder::query()->lockForUpdate()->firstWhere('code', self::orderCode($content));
                $note = self::problem($order, $amount, $content);
                DB::table('payments')->insert(['provider' => 'sepay', 'provider_ref' => $ref, 'amount' => $amount, 'content' => mb_substr($content, 0, 500),
                    'bank_ref' => mb_substr($bankRef, 0, 100), 'store_order_id' => $note === '' ? $order->id : null, 'status' => $note === '' ? 'store' : 'unmatched',
                    'note' => $note === '' ? "Đơn {$order->code}" : $note, 'paid_at' => $at, 'created_at' => now()]);

                return [$order, $note, $note === '' && self::markPaid($order, 'SePay')];
            });
        } catch (UniqueConstraintViolationException) {
            return $duplicate;      // SePay gửi lại gần như cùng lúc
        }
        if ($fresh) {
            self::announce($order);
        } elseif ($note !== '') {
            Telegram::unmatched($amount, $note);
        }

        return ['status' => $note === '' ? 'store' : 'unmatched', 'note' => $note];
    }

    /** Gắn tay một khoản không khớp vào đơn, ví dụ khách ghi thiếu nội dung. */
    public static function attach(int $paymentId, string $code, string $by): void
    {
        [$order, $fresh] = DB::transaction(function () use ($paymentId, $code, $by) {
            $order = StoreOrder::query()->lockForUpdate()->firstWhere('code', $code) ?? throw ApiException::invalid('Không có đơn này. Kiểm tra lại mã đơn, ví dụ DH2612284731.');
            $payment = DB::table('payments')->lockForUpdate()->find($paymentId);
            if (! $payment || $payment->status !== 'unmatched') {
                throw ApiException::invalid('Khoản này đã được xử lý rồi. Tải lại trang để xem.');
            }
            if ($order->status === 'canceled' || $order->payment === 'refunded') {
                throw ApiException::invalid('Đơn này đã hủy hoặc đã hoàn tiền. Chuyển trả khách, rồi bấm Bỏ qua khoản này.');
            }
            DB::table('payments')->where('id', $paymentId)->update(['status' => 'store', 'store_order_id' => $order->id, 'note' => "Gắn tay vào đơn {$order->code}"]);

            return [$order, self::markPaid($order, $by)];
        });
        if ($fresh) {
            self::announce($order);
        }
    }

    /** Trả false khi nhân viên đã bấm Đã nhận tiền từ trước. */
    private static function markPaid(StoreOrder $order, string $by): bool
    {
        if ($order->payment !== 'unpaid') {
            return false;
        }
        $order->fill(['payment' => 'paid', 'paid_at' => now()])->save();
        $order->log($by, 'Đã nhận tiền chuyển khoản');

        return true;
    }

    private static function announce(StoreOrder $order): void
    {
        defer(function () use ($order) {
            Store::tellZalo($order, 1);
            Telegram::send("Đơn {$order->code} đã nhận tiền: ".number_format($order->total, 0, ',', '.').'đ.');
        })->always();
    }

    /** Lý do không tự xác nhận được, '' = khớp. */
    private static function problem(?StoreOrder $order, int $amount, string $content): string
    {
        $money = fn (int $n) => number_format($n, 0, ',', '.').'đ';

        return match (true) {
            self::orderCode($content) === '' => 'Nội dung không có mã đơn DH...',
            ! $order => 'Không có đơn '.self::orderCode($content),
            $order->status === 'canceled' => "Đơn {$order->code} đã hủy. Liên hệ khách để trả tiền hoặc đặt lại",
            $order->payment === 'refunded' => "Đơn {$order->code} đã hoàn tiền",
            $amount !== $order->total => "Đơn {$order->code} cần {$money($order->total)}, khách chuyển {$money($amount)}",
            DB::table('payments')->where('store_order_id', $order->id)->exists() => "Đơn {$order->code} đã nhận tiền trước đó, khách có thể chuyển hai lần",
            default => '',
        };
    }
}

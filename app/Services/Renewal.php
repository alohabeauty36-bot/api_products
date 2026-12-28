<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Account;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Gia hạn tài khoản và ghi lại để tính doanh thu. Dùng chung cho trang quản trị và tiền chuyển khoản tự về. */
class Renewal
{
    /** Cộng thêm số tháng, tính từ ngày hết hạn cũ; đã hết hạn thì tính từ hôm nay. */
    public static function apply(Account $account, int $months, int $amount, string $source, string $note = '',
        ?int $paymentId = null, string $by = ''): void
    {
        if ($account->isAdmin()) {
            throw ApiException::invalid('Tài khoản quản trị không có hạn, không cần gia hạn.');
        }
        DB::transaction(function () use ($account, $months, $amount, $source, $note, $paymentId, $by) {
            $fresh = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $before = $fresh->expires_at;
            $from = $before?->isFuture() ? $before : now();
            $after = self::endOfDay($from->copy()->addMonthsNoOverflow($months));
            $account->update(['expires_at' => $after]);
            DB::table('renewals')->insert(['account_id' => $account->id, 'username' => $account->username, 'plan' => $account->plan,
                'months' => $months, 'amount' => $amount, 'source' => $source, 'payment_id' => $paymentId,
                'note' => mb_substr($note, 0, 300), 'by' => mb_substr($by, 0, 100),
                'expires_before' => $before, 'expires_after' => $after, 'created_at' => now()]);
        });
    }

    /** Chỉ hủy được lần gần nhất, khi ngày hết hạn chưa bị sửa tay sau đó: hủy lần ở giữa thì không biết trả về ngày nào. */
    public static function undo(Account $account, int $renewalId, string $by): void
    {
        DB::transaction(function () use ($account, $renewalId, $by) {
            $fresh = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $last = DB::table('renewals')->where('account_id', $account->id)->whereNull('reverted_at')->orderByDesc('id')->lockForUpdate()->first();
            if ($last?->id !== $renewalId) {
                throw ApiException::invalid('Chỉ hủy được lần gia hạn gần nhất. Đóng cửa sổ rồi mở lại để xem lịch sử mới.');
            }
            if ($fresh->expires_at?->format('Y-m-d H:i:s') !== $last->expires_after) {
                throw ApiException::invalid('Ngày hết hạn đã được sửa sau lần gia hạn này nên không tự trả lại được. Sửa ngày ở tab Thông tin.');
            }
            $fresh->update(['expires_at' => $last->expires_before]);
            DB::table('renewals')->where('id', $last->id)->update(['reverted_at' => now(), 'note' => mb_substr(implode('. ', array_filter(["$by đã hủy", $last->note])), 0, 300)]);
            if ($last->payment_id) {
                DB::table('payments')->where('id', $last->payment_id)->update(['status' => 'unmatched', 'note' => 'Đã hủy lần gia hạn từ khoản này']);
            }
        });
    }

    public static function endOfDay(CarbonInterface $date): CarbonInterface
    {
        return $date->setTime(23, 59, 59);
    }
}

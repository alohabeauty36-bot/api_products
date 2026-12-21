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
        ?int $paymentId = null, string $by = ''): Account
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

        return $account;
    }

    public static function endOfDay(CarbonInterface $date): CarbonInterface
    {
        return $date->setTime(23, 59, 59);
    }
}

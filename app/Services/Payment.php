<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Khách tự gia hạn bằng chuyển khoản. Khách chuyển đúng số tiền trong bảng giá, nội dung có mã của mình (ví dụ GH15);
 * SePay báo giao dịch về, máy chủ khớp mã và số tiền rồi cộng tháng. Khoản không khớp chờ bạn xử lý tay.
 */
class Payment
{
    /** Số tháng bán được. */
    public const MONTHS = [1, 3, 6, 12];

    /** Ngân hàng hay dùng và mã BIN của NAPAS, để tạo mã VietQR. */
    public const BANKS = [
        '970436' => 'Vietcombank', '970415' => 'VietinBank', '970418' => 'BIDV', '970405' => 'Agribank',
        '970407' => 'Techcombank', '970422' => 'MB Bank', '970416' => 'ACB', '970432' => 'VPBank',
        '970423' => 'TPBank', '970403' => 'Sacombank', '970441' => 'VIB', '970443' => 'SHB',
        '970437' => 'HDBank', '970448' => 'OCB', '970426' => 'MSB', '970440' => 'SeABank',
        '970431' => 'Eximbank', '970449' => 'LPBank', '970428' => 'Nam A Bank', '970454' => 'BVBank',
    ];

    public const DEFAULTS = ['enabled' => false, 'prefix' => 'GH', 'bank_bin' => '', 'account_no' => '', 'account_name' => '',
        'prices' => [], 'webhook_key' => ''];

    public static function config(): array
    {
        $saved = json_decode(Setting::all()['pay_json'], true);

        return array_merge(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
    }

    public static function save(array $values): array
    {
        $config = array_merge(self::config(), array_intersect_key($values, self::DEFAULTS));
        Setting::put(['pay_json' => json_encode($config, JSON_UNESCAPED_UNICODE)]);

        return $config;
    }

    /** Đủ thông tin để khách chuyển khoản. */
    public static function ready(?array $config = null): bool
    {
        $config ??= self::config();

        return $config['enabled'] && $config['bank_bin'] !== '' && $config['account_no'] !== '' && $config['account_name'] !== '';
    }

    /** Mã khách ghi vào nội dung chuyển khoản: tiền tố và số tài khoản, ngân hàng nào cũng giữ nguyên được. */
    public static function code(Account $account, ?array $config = null): string
    {
        return ($config ?? self::config())['prefix'].$account->id;
    }

    /** Giá gia hạn số tháng này cho gói của khách, null = không bán. */
    public static function price(Account $account, int $months, ?array $config = null): ?int
    {
        $price = ($config ?? self::config())['prices'][$account->plan][(string) $months] ?? null;

        return is_int($price) && $price > 0 ? $price : null;
    }

    /** Bảng giá của gói khách: [{months, amount}]. */
    public static function prices(Account $account, ?array $config = null): array
    {
        $config ??= self::config();

        return array_values(array_filter(array_map(fn (int $m) => ($p = self::price($account, $m, $config)) ? ['months' => $m, 'amount' => $p] : null,
            self::MONTHS)));
    }

    /** Thông tin chuyển khoản của một khách, cho app (/me) và trang quản trị. null = chưa bật hoặc không bán cho gói này. */
    public static function forAccount(Account $account): ?array
    {
        $config = self::config();
        $prices = self::prices($account, $config);
        if ($account->isAdmin() || ! self::ready($config) || ! $prices) {
            return null;
        }
        $code = self::code($account, $config);

        return ['code' => $code, 'bank' => self::BANKS[$config['bank_bin']] ?? $config['bank_bin'], 'account_no' => $config['account_no'],
            'account_name' => $config['account_name'],
            'prices' => array_map(fn ($p) => $p + ['qr' => self::vietQr($config, $p['amount'], $code)], $prices)];
    }

    /** Chuỗi VietQR (chuẩn EMVCo của NAPAS) có sẵn số tiền và nội dung: app ngân hàng quét là điền đủ. */
    public static function vietQr(array $config, int $amount, string $content): string
    {
        $f = fn (string $id, string $value) => $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
        $bank = $f('00', 'A000000727').$f('01', $f('00', $config['bank_bin']).$f('01', $config['account_no'])).$f('02', 'QRIBFTTA');
        $text = $f('00', '01').$f('01', '12').$f('38', $bank).$f('53', '704').$f('54', (string) $amount).$f('58', 'VN')
            .$f('62', $f('08', $content)).'6304';

        return $text.strtoupper(str_pad(dechex(self::crc16($text)), 4, '0', STR_PAD_LEFT));
    }

    private static function crc16(string $data): int
    {
        $crc = 0xFFFF;
        foreach (str_split($data) as $char) {
            $crc ^= ord($char) << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = $crc & 0x8000 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return $crc;
    }

    /**
     * Một giao dịch SePay báo về. Ghi lại mọi khoản tiền vào; khớp mã khách và đúng giá thì gia hạn ngay.
     *
     * @return array{status: string, note: string}
     */
    public static function receive(string $ref, int $amount, string $content, string $bankRef, string $paidAt): array
    {
        $config = self::config();
        if (DB::table('payments')->where('provider', 'sepay')->where('provider_ref', $ref)->exists()) {
            return ['status' => 'duplicate', 'note' => 'Giao dịch đã nhận trước đó'];
        }
        [$account, $status, $note] = self::match($config, $amount, $content);
        $months = $account ? self::monthsFor($account, $amount, $config) : null;
        $paidAt = rescue(fn () => \Illuminate\Support\Carbon::parse($paidAt, config('app.timezone')), now(), false);

        try {
            return self::store($ref, $amount, $content, $bankRef, $paidAt, $account, $status, $note, $months);
        } catch (UniqueConstraintViolationException) {
            // SePay gửi lại cùng giao dịch gần như cùng lúc: lượt kia đã ghi và gia hạn rồi
            return ['status' => 'duplicate', 'note' => 'Giao dịch đã nhận trước đó'];
        }
    }

    private static function store(string $ref, int $amount, string $content, string $bankRef, CarbonInterface $paidAt, ?Account $account,
        string $status, string $note, ?int $months): array
    {
        return DB::transaction(function () use ($ref, $amount, $content, $bankRef, $paidAt, $account, $status, $note, $months) {
            $id = DB::table('payments')->insertGetId(['provider' => 'sepay', 'provider_ref' => $ref, 'amount' => $amount,
                'content' => mb_substr($content, 0, 500), 'bank_ref' => mb_substr($bankRef, 0, 100), 'account_id' => $account?->id,
                'status' => $status, 'note' => $note, 'paid_at' => $paidAt, 'created_at' => now()]);
            if ($status === 'applied') {
                Renewal::apply($account, $months, $amount, 'bank', "Chuyển khoản $content", $id);
            }

            return ['status' => $status, 'note' => $note];
        });
    }

    /** Xử lý tay một khoản không khớp: gia hạn cho khách bạn chọn. */
    public static function applyManually(int $paymentId, Account $account, int $months, string $by): void
    {
        DB::transaction(function () use ($paymentId, $account, $months, $by) {
            $payment = DB::table('payments')->lockForUpdate()->find($paymentId);
            if (! $payment || $payment->status === 'applied') {
                throw \App\Exceptions\ApiException::invalid('Khoản này đã được gia hạn rồi. Tải lại trang để xem.');
            }
            DB::table('payments')->where('id', $paymentId)->update(['status' => 'applied', 'account_id' => $account->id,
                'note' => mb_substr("Bạn gia hạn tay $months tháng", 0, 300)]);
            Renewal::apply($account, $months, (int) $payment->amount, 'bank', "Chuyển khoản {$payment->content}", $paymentId, $by);
        });
    }

    /** @return array{0: ?Account, 1: string, 2: string} */
    private static function match(array $config, int $amount, string $content): array
    {
        $prefix = preg_quote($config['prefix'], '/');
        if (! $config['enabled'] || ! preg_match("/(?<![A-Za-z0-9])$prefix\\s*0*(\\d{1,9})(?!\\d)/i", $content, $m)) {
            return [null, 'unmatched', 'Nội dung không có mã khách '.$config['prefix'].'...'];
        }
        $account = Account::query()->find((int) $m[1]);
        if (! $account || $account->isAdmin()) {
            return [null, 'unmatched', "Không có khách mã {$config['prefix']}{$m[1]}"];
        }
        if (self::monthsFor($account, $amount, $config) === null) {
            $list = implode(', ', array_map(fn ($p) => "{$p['months']} tháng ".number_format($p['amount'], 0, ',', '.').'đ', self::prices($account, $config)));

            return [$account, 'unmatched', 'Số tiền '.number_format($amount, 0, ',', '.').'đ không khớp bảng giá'.($list ? " ($list)" : '')];
        }

        return [$account, 'applied', ''];
    }

    private static function monthsFor(Account $account, int $amount, array $config): ?int
    {
        foreach (self::MONTHS as $months) {
            if (self::price($account, $months, $config) === $amount) {
                return $months;
            }
        }

        return null;
    }
}

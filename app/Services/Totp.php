<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Support\Facades\DB;

/** Xác minh 2 bước theo RFC 6238, dùng được với Google Authenticator, Microsoft Authenticator, Authy... */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        return implode('', array_map(fn () => self::ALPHABET[random_int(0, 31)], range(1, 32)));
    }

    public static function code(string $secret, int $step): string
    {
        $bits = implode('', array_map(fn ($c) => str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT), str_split($secret)));
        $key = implode('', array_map(fn ($b) => chr(bindec($b)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $at = ord($hash[19]) & 15;

        return str_pad((string) ((unpack('N', substr($hash, $at, 4))[1] & 0x7FFFFFFF) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Bước thời gian khớp với mã, null = sai. Cho lệch 30 giây mỗi bên. */
    public static function match(string $secret, string $otp, int $after = 0): ?int
    {
        $now = intdiv(now()->getTimestamp(), 30);
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if ($step > $after && hash_equals(self::code($secret, $step), $otp)) {
                return $step;
            }
        }

        return null;
    }

    /** Mã từ điện thoại, hoặc một mã dự phòng (dùng xong là bỏ). */
    public static function accept(Account $account, string $input): bool
    {
        $input = strtolower(preg_replace('/[\s-]/', '', $input));
        if (preg_match('/^\d{6}$/', $input)) {
            $step = self::match((string) $account->totp_secret, $input, (int) $account->totp_step);

            // Ghi có điều kiện: hai lượt cùng mã, cùng lúc thì chỉ một lượt được
            return $step !== null && Account::query()->whereKey($account->id)->where('totp_step', '<', $step)->update(['totp_step' => $step]) === 1;
        }

        return DB::transaction(function () use ($account, $input) {
            $row = Account::query()->lockForUpdate()->find($account->id);
            $codes = $row->recovery_codes ?? [];
            $left = array_values(array_diff($codes, [hash('sha256', $input)]));
            if (count($left) === count($codes)) {
                return false;
            }
            $row->update(['recovery_codes' => $left]);
            $account->refresh();

            return true;
        });
    }

    /** @return array{list<string>, list<string>} mã để đưa cho người dùng, và mã băm để lưu */
    public static function recoveryCodes(): array
    {
        $codes = array_map(fn () => bin2hex(random_bytes(5)), range(1, 8));

        return [array_map(fn ($c) => substr($c, 0, 5).'-'.substr($c, 5), $codes), array_map(fn ($c) => hash('sha256', $c), $codes)];
    }
}

<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Kiểm tra tên, mật khẩu và chặn dò mật khẩu. Dùng chung cho app và trang quản trị. */
class LoginService
{
    private const DUMMY_HASH = '$2y$12$aaaaaaaaaaaaaaaaaaaaaabbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function check(Request $request): Account
    {
        $data = $request->validate(['username' => 'required|string|max:100', 'password' => 'required|string|max:200']);
        $username = AdminAccount::normalize($data['username']);
        $request->attributes->set('tried', $username);      // cho nhật ký, kể cả khi bị từ chối
        $ip = IpGuard::key((string) $request->ip());
        $seconds = config('shoppe.login_minutes') * 60;
        $keys = [
            'login:'.sha1($username.'|'.$ip) => config('shoppe.login_tries'),
            'login-ip:'.$ip => config('shoppe.login_tries') * 10,     // một máy dò nhiều tên
        ];
        foreach ($keys as $key => $max) {
            if (! Attempts::take($key, $max, $seconds)) {
                throw new ApiException(429, 'RATE_LIMITED', 'Thử sai quá nhiều lần. Chờ '.Attempts::minutesLeft($key).' phút rồi thử lại.');
            }
        }

        $account = Account::query()->where('username', $username)->first();
        // Tên không có vẫn băm một lần, để thời gian trả lời không lộ tên nào có thật
        $ok = Hash::check($data['password'], $account?->password_hash ?? self::DUMMY_HASH);
        if (! $account || ! $ok) {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Sai tên đăng nhập hoặc mật khẩu.');
        }
        [$mine, $all] = array_keys($keys);
        RateLimiter::clear($mine);
        Attempts::giveBack($all, $seconds);      // đăng nhập đúng thì không tính

        return $account;
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Token;
use App\Services\Attempts;
use App\Services\LoginService;
use App\Services\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

class SessionController
{
    public function login(Request $request, LoginService $login): JsonResponse
    {
        $account = $login->check($request);
        if (! $account->isAdmin()) {
            throw new ApiException(403, 'ADMIN_ONLY', 'Trang này chỉ dành cho tài khoản quản trị.');
        }
        $account->assertUsable();
        if ($account->totp_secret !== null) {
            self::checkOtp($account, (string) $request->input('otp'));
        }
        $account->tokens()->where('scope', Token::ADMIN)->where('expires_at', '<', now())->delete();

        return response()->json(['token' => Token::issue($account, Token::ADMIN), 'account' => $account->toApi()]);
    }

    /** Mã xác minh 2 bước. Sai 5 lần thì chờ 15 phút. */
    public static function checkOtp(Account $account, string $otp): void
    {
        if (trim($otp) === '') {
            throw new ApiException(401, 'OTP_REQUIRED', 'Nhập mã 6 số trong ứng dụng xác minh trên điện thoại.');
        }
        $key = "otp:$account->id";
        if (! Attempts::take($key, 5, 900)) {
            throw new ApiException(429, 'RATE_LIMITED', 'Nhập sai mã quá nhiều lần. Chờ '.Attempts::minutesLeft($key).' phút rồi thử lại.');
        }
        if (! Totp::accept($account, $otp)) {
            throw new ApiException(401, 'OTP_INVALID', 'Mã xác minh không đúng hoặc đã dùng rồi. Chờ mã mới trên điện thoại rồi nhập lại.');
        }
        RateLimiter::clear($key);
    }

    /** Gõ lại mật khẩu, kèm mã xác minh nếu bật, trước việc hệ trọng: chiếm được phiên thôi thì không làm được. Sai 5 lần thì chờ 15 phút. */
    public static function confirmPassword(Request $request, #[SensitiveParameter] string $password, string $otp): void
    {
        $me = $request->attributes->get('account');
        $key = "confirm:$me->id";
        if (! Attempts::take($key, 5, 900)) {
            throw new ApiException(429, 'RATE_LIMITED', 'Gõ sai mật khẩu quá nhiều lần. Chờ '.Attempts::minutesLeft($key).' phút rồi thử lại.');
        }
        if (! Hash::check($password, $me->password_hash)) {
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Mật khẩu đăng nhập trang quản trị không đúng. Gõ lại mật khẩu bạn dùng để vào trang này.');
        }
        RateLimiter::clear($key);       // mật khẩu đúng rồi, mã xác minh đếm riêng
        if ($me->totp_secret !== null) {
            self::checkOtp($me, $otp);
        }
    }

    public function logout(Request $request): Response
    {
        $request->attributes->get('token')->delete();

        return response()->noContent();
    }
}

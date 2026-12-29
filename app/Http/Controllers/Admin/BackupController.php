<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Services\Backup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Tải bản sao lưu. File có khóa mã hóa và mọi dữ liệu khách nên phải gõ lại mật khẩu quản trị, chiếm được phiên thôi thì không tải được. */
class BackupController
{
    public function create(Request $request): BinaryFileResponse
    {
        $data = $request->validate(['password' => 'required|string|max:200', 'otp' => 'nullable|string|max:20', 'backup_password' => 'required|string|min:12|max:100'],
            ['backup_password.min' => 'Mật khẩu của file cần ít nhất 12 ký tự.'], ['password' => 'mật khẩu đăng nhập', 'backup_password' => 'mật khẩu của file']);
        $me = $request->attributes->get('account');
        $key = "backup:$me->id";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new ApiException(429, 'RATE_LIMITED', 'Gõ sai mật khẩu quá nhiều lần. Chờ '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' phút rồi thử lại.');
        }
        if (! Hash::check($data['password'], $me->password_hash)) {
            RateLimiter::hit($key, 900);
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Mật khẩu đăng nhập trang quản trị không đúng. Gõ lại mật khẩu bạn dùng để vào trang này.');
        }
        if ($me->totp_secret !== null) {
            SessionController::checkOtp($me, (string) ($data['otp'] ?? ''));
        }
        RateLimiter::clear($key);
        $path = Backup::create($data['backup_password']);
        Setting::put(['backup_at' => now()->toIso8601String()]);

        return response()->download($path, 'sao-luu-app-shoppe-'.now()->format('Y-m-d-Hi').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}

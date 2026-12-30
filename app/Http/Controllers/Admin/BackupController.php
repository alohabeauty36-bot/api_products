<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Services\Backup;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Tải bản sao lưu. File có khóa mã hóa và mọi dữ liệu khách nên phải gõ lại mật khẩu quản trị, chiếm được phiên thôi thì không tải được. */
class BackupController
{
    public function create(Request $request): BinaryFileResponse
    {
        $data = $request->validate(['password' => 'required|string|max:200', 'otp' => 'nullable|string|max:20', 'backup_password' => 'required|string|min:12|max:100'],
            ['backup_password.min' => 'Mật khẩu của file cần ít nhất 12 ký tự.'], ['password' => 'mật khẩu đăng nhập', 'backup_password' => 'mật khẩu của file']);
        SessionController::confirmPassword($request, $data['password'], (string) ($data['otp'] ?? ''));
        $path = Backup::create($data['backup_password']);
        Setting::put(['backup_at' => now()->toIso8601String()]);

        return response()->download($path, 'sao-luu-app-shoppe-'.now()->format('Y-m-d-Hi').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}

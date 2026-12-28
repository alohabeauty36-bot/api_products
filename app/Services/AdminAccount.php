<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDOException;

/** Tạo tài khoản quản trị hoặc đặt lại mật khẩu (tắt luôn xác minh 2 bước). Dùng chung cho lệnh quan-tri:tao và trang /cai-dat. */
class AdminAccount
{
    public static function normalize(?string $username): string
    {
        return mb_strtolower(trim((string) $username));
    }

    /** Lý do tên không dùng được, '' = được. */
    public static function usernameProblem(string $username): string
    {
        return preg_match('/^[a-z0-9._@+-]{1,100}$/', $username)
            ? '' : 'Tên đăng nhập chỉ gồm chữ không dấu, số và các ký tự . _ - @ +';
    }

    public static function passwordProblem(string $password): string
    {
        return mb_strlen($password) < 10 || strlen($password) > 72
            ? 'Mật khẩu quản trị phải có từ 10 đến 72 ký tự.' : '';
    }

    /** Tên đang là của khách thì không được biến thành quản trị. Cần có bảng rồi mới hỏi được. */
    public static function takenProblem(string $username): string
    {
        return Account::query()->where('username', $username)->where('plan', '!=', 'admin')->exists()
            ? "\"$username\" là tài khoản của khách. Chọn tên khác cho tài khoản quản trị." : '';
    }

    /** @return bool true = tạo mới, false = đặt lại mật khẩu */
    public static function save(string $username, string $password): bool
    {
        return DB::transaction(function () use ($username, $password) {
            $account = Account::query()->firstOrNew(['username' => $username]);
            $created = ! $account->exists;
            $account->fill(['plan' => 'admin', 'password_hash' => Hash::make($password), 'locked' => false,
                'max_shops' => null, 'max_devices' => null, 'expires_at' => null, 'permissions' => null,
                'full_name' => $account->full_name ?: 'Quản trị viên',
                'totp_secret' => null, 'totp_pending' => null, 'recovery_codes' => null])->save();
            $account->tokens()->delete();
            Security::put(['admin_ips' => []]);      // đường cứu khi tự khóa mình ở ngoài

            return $created;
        });
    }

    public static function databaseError(PDOException $e): string
    {
        $text = $e->getMessage();

        return match (true) {
            str_contains($text, '[1045]'), str_contains($text, '[1698]') => 'MySQL không nhận tên hoặc mật khẩu. Kiểm tra DB_USERNAME, DB_PASSWORD trong file .env.',
            str_contains($text, '[1044]') => 'Tài khoản MySQL chưa được cấp quyền trên database. Vào mục MySQL của hosting, thêm user vào database với toàn bộ quyền.',
            str_contains($text, '[1049]') => 'Không có database tên này. Kiểm tra DB_DATABASE trong file .env.',
            str_contains($text, '[2002]') => 'Không nối được MySQL. Kiểm tra MySQL đã bật chưa, và DB_HOST, DB_PORT trong file .env.',
            str_contains($text, '[42S02]') => 'Chưa có bảng dữ liệu. Chạy "php artisan migrate" trước.',
            default => 'MySQL báo lỗi. Xem chi tiết trong storage/logs.',
        };
    }
}

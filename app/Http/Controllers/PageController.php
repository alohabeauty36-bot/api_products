<?php

namespace App\Http\Controllers;

use App\Services\AdminAccount;
use App\Services\IpGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use PDOException;

/** Hai trang web: quản trị, và cài đặt lần đầu cho hosting không có dòng lệnh. */
class PageController
{
    private const SETUP_KEY_MIN = 16;

    public function admin(): Response
    {
        return $this->page('admin');
    }

    public function setup(): Response
    {
        $this->assertSetupOpen();

        return $this->page('setup');
    }

    /** Tạo hoặc cập nhật bảng, rồi tạo tài khoản quản trị (hoặc đặt lại mật khẩu nếu đã có). */
    public function runSetup(Request $request): Response
    {
        $this->assertSetupOpen();
        $limit = 'setup:'.IpGuard::key((string) $request->ip());
        if (RateLimiter::tooManyAttempts($limit, 10)) {
            return $this->page('setup', ['error' => 'Thử sai quá nhiều lần. Chờ 15 phút rồi thử lại.'], 429);
        }
        $key = (string) config('shoppe.setup_key');
        if (strlen($key) < self::SETUP_KEY_MIN) {
            return $this->page('setup', ['error' => 'SETUP_KEY trong file .env quá ngắn. Đặt ít nhất '.self::SETUP_KEY_MIN.' ký tự.'], 422);
        }
        if (! hash_equals($key, (string) $request->input('key'))) {
            RateLimiter::hit($limit, 900);

            return $this->page('setup', ['error' => 'Mã cài đặt không khớp với SETUP_KEY trong file .env.'], 403);
        }

        $username = AdminAccount::normalize($request->input('username'));
        $password = (string) $request->input('password');
        $withAccount = $username !== '' || $password !== '';      // bỏ trống cả hai: chỉ cập nhật bảng
        $error = $withAccount ? AdminAccount::usernameProblem($username) ?: AdminAccount::passwordProblem($password) : '';
        if ($error) {
            return $this->page('setup', ['error' => $error, 'username' => $username], 422);
        }

        try {
            Artisan::call('migrate', ['--force' => true]);
            if ($withAccount) {
                if ($error = AdminAccount::takenProblem($username)) {
                    return $this->page('setup', ['error' => $error, 'username' => $username], 422);
                }
                AdminAccount::save($username, $password);
            }
        } catch (PDOException $e) {
            report($e);

            return $this->page('setup', ['error' => AdminAccount::databaseError($e), 'username' => $username], 500);
        }

        return $this->page('setup', ['done' => true, 'username' => $username]);
    }

    private function assertSetupOpen(): void
    {
        abort_if(config('shoppe.setup_key') === '', 404);
    }

    /** Riêng trang quản trị hiện được ảnh từ nơi khác, để xem thử banner trên Google Drive. */
    private function page(string $view, array $data = [], int $status = 200): Response
    {
        $images = $view === 'admin' ? ' https:' : '';

        return response()->view($view, $data, $status)->withHeaders([
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:$images; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
            'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

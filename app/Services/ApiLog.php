<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Token;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Nhật ký gọi API. Không bao giờ ghi nội dung gửi lên, mật khẩu, token hay tham số trên địa chỉ.
 * Ghi lỗi thì bỏ qua: nhật ký hỏng không được làm hỏng API của khách.
 */
class ApiLog
{
    public const SLOW_MS = 3000;

    /** Số dòng mỗi phút cho một địa chỉ IP chưa đăng nhập, để người lạ quét địa chỉ không làm đầy database. */
    private const ANONYMOUS_PER_MINUTE = 60;

    /** Số lần mỗi giờ một tài khoản được gửi báo cáo lỗi từ app. */
    private const CLIENT_PER_HOUR = 60;

    public static function record(Request $request, Response $response, int $ms): void
    {
        try {
            $account = self::account($request);
            $status = $response->getStatusCode();
            $route = (string) $request->route()?->uri();
            $admin = $request->is('v1/admin', 'v1/admin/*');
            $error = $status >= 400 && $response instanceof JsonResponse ? (array) ($response->getData(true)['error'] ?? []) : [];
            IpGuard::watch($request, $status, (string) ($error['code'] ?? ''));
            // Trang quản trị: ghi lượt thay đổi và lượt lỗi, không ghi lượt xem. Báo cáo lỗi của app: đã có từng dòng riêng
            if ((($admin && $request->isMethodSafe()) || $route === 'v1/app/errors') && $status < 400) {
                return;
            }
            if (! $account && ! RateLimiter::attempt('log:'.IpGuard::key((string) $request->ip()), self::ANONYMOUS_PER_MINUTE, fn () => true)) {
                return;
            }
            self::insert([self::who($request, $account) + [
                'created_at' => now(), 'source' => $admin ? 'admin' : 'app', 'method' => $request->method(), 'route' => $route,
                'path' => '/'.$request->path(), 'status' => $status, 'code' => (string) ($error['code'] ?? ''),
                'message' => (string) ($error['message'] ?? ($admin ? self::changed($request) : '')), 'ms' => $ms]]);
            self::prune();
        } catch (Throwable) {
            // bảng chưa tạo, database đang lỗi: lỗi thật đã được ErrorLog ghi
        }
    }

    /** Tên các ô đã gửi lên, không ghi giá trị. */
    private static function changed(Request $request): string
    {
        $keys = array_filter(array_keys($request->json()->all()), fn ($k) => ! in_array($k, ['username', 'password', 'otp'], true) || ! $request->is('v1/admin/login'));

        return $keys ? 'Đã gửi: '.implode(', ', $keys) : '';
    }

    /** Lỗi app gặp mà máy chủ không thấy: mất mạng, hết thời gian chờ, hosting trả trang lỗi. */
    public static function recordFromClient(Request $request, array $errors): void
    {
        $account = $request->attributes->get('account');
        if (! RateLimiter::attempt("log-client:$account->id", self::CLIENT_PER_HOUR, fn () => true, 3600)) {
            return;
        }
        $who = self::who($request, $account);
        self::insert(array_map(fn (array $e) => $who + [
            'created_at' => now()->subSeconds((int) $e['ago']), 'source' => 'client', 'method' => $e['method'], 'route' => '',
            'path' => '/v1'.strtok($e['path'], '?'), 'status' => (int) ($e['status'] ?? 0), 'code' => $e['code'],
            'message' => (string) ($e['message'] ?? ''), 'ms' => (int) ($e['ms'] ?? 0)], $errors));
    }

    /** Biết là khách nào cả khi bị từ chối: đăng nhập sai, hoặc app quá cũ nên chưa tới bước kiểm tra token. */
    private static function account(Request $request): ?Account
    {
        if ($tried = (string) $request->attributes->get('tried')) {
            return Account::query()->where('username', $tried)->first();
        }
        if (! $request->attributes->get('account') && $token = Token::find($request->bearerToken(), Token::APP)) {
            $request->attributes->set('token', $token);
            $request->attributes->set('account', $token->account);
        }

        return $request->attributes->get('account');
    }

    private static function who(Request $request, ?Account $account): array
    {
        $token = $request->attributes->get('token');
        $device = $request->attributes->get('device') ?? ($token instanceof Token ? $token->device : null);

        return ['account_id' => $account?->id, 'username' => $account?->username ?? self::mask((string) $request->attributes->get('tried')),
            'device' => $device?->shortCode() ?? '', 'app_version' => (string) $request->header('X-App-Version'), 'ip' => (string) $request->ip()];
    }

    /** Tên không có trong hệ thống: che bớt, vì người dùng hay gõ nhầm mật khẩu vào ô tên. */
    private static function mask(string $name): string
    {
        return $name === '' ? '' : mb_substr($name, 0, 2).'***';
    }

    private static function insert(array $rows): void
    {
        $max = ['username' => 100, 'app_version' => 20, 'method' => 10, 'route' => 100, 'path' => 200, 'code' => 40, 'message' => 500, 'ip' => 45];
        DB::table('api_logs')->insert(array_map(function (array $row) use ($max) {
            foreach ($max as $key => $n) {
                $row[$key] = mb_substr(mb_scrub($row[$key]), 0, $n);
            }

            return $row;
        }, $rows));
    }

    /** Thỉnh thoảng dọn dòng cũ, vì hosting có thể không đặt Cron Job. */
    private static function prune(): void
    {
        if (random_int(1, 300) === 1) {
            DB::table('api_logs')->where('created_at', '<', now()->subDays(config('shoppe.log_days')))->limit(5000)->delete();
            DB::table('server_errors')->where('last_at', '<', now()->subDays(config('shoppe.error_days')))->delete();
            DB::table('api_logs')->where('created_at', '<', now()->subDays(config('shoppe.ip_days')))->where('ip', '!=', '')->limit(5000)->update(['ip' => '']);
            DB::table('ip_blocks')->where('until', '<', now())->delete();
            DB::table('tokens')->where('expires_at', '<', now())->delete();
            self::sweepCache();
        }
        if (random_int(1, 50) === 1) {
            DB::table('request_nonces')->where('created_at', '<', now()->subMinutes(15))->limit(5000)->delete();
        }
    }

    /** Laravel không tự xóa file đếm giới hạn tốc độ đã hết hạn, để lâu thì hết số file cho phép của hosting. */
    private static function sweepCache(): void
    {
        $left = 2000;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(storage_path('framework/cache/data'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getFilename() !== '.gitkeep' && $file->getMTime() < time() - 86400) {
                @unlink($file->getPathname());
                if (--$left === 0) {
                    return;
                }
            }
        }
    }
}

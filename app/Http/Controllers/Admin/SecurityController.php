<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Setting;
use App\Models\Token;
use App\Services\IpGuard;
use App\Services\Security;
use App\Services\Telegram;
use App\Services\Totp;
use App\Services\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Bảo mật: chống tấn công, IP bị chặn, phiên quản trị, xác minh 2 bước, tự kiểm tra. */
class SecurityController
{
    public function show(Request $request): JsonResponse
    {
        $me = $request->attributes->get('account');
        $now = $request->attributes->get('token');
        $iso = fn (?string $t) => $t ? Carbon::parse($t)->toIso8601String() : null;

        return response()->json([
            'settings' => Security::all(),
            'my_ip' => IpGuard::key((string) $request->ip()),
            'two_step' => $me->totp_secret !== null,
            'recovery_left' => count($me->recovery_codes ?? []),
            'blocks' => DB::table('ip_blocks')->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()))->orderByDesc('created_at')->limit(500)->get()
                ->map(fn ($b) => ['id' => $b->id, 'ip' => $b->ip, 'auto' => (bool) $b->auto, 'reason' => $b->reason, 'until' => $iso($b->until), 'created_at' => $iso($b->created_at)]),
            'sessions' => Token::query()->where('scope', Token::ADMIN)->where('expires_at', '>', now())->with('account')->orderByDesc('last_used_at')->get()
                ->map(fn (Token $t) => ['id' => $t->id, 'username' => $t->account->username, 'ip' => $t->ip, 'agent' => $t->agent, 'current' => $t->is($now),
                    'created_at' => $t->created_at->toIso8601String(), 'last_used_at' => $t->last_used_at?->toIso8601String()]),
            'app_sessions' => Token::query()->where('scope', Token::APP)->count(),
            'checks' => $this->checks($request),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'require_signature' => 'boolean', 'require_shop' => 'boolean', 'auto_block' => 'boolean', 'token_days' => 'integer|min:1|max:365',
            'block_after' => 'integer|min:10|max:10000', 'block_minutes' => 'integer|min:1|max:10080', 'admin_idle_minutes' => 'integer|min:5|max:720',
            'admin_ips' => 'list|max:50', 'admin_ips.*' => 'required|string|ip',
        ]);
        if (isset($data['admin_ips'])) {
            $data['admin_ips'] = array_values(array_unique(array_map(IpGuard::key(...), $data['admin_ips'])));
            if ($data['admin_ips'] && ! in_array($mine = IpGuard::key((string) $request->ip()), $data['admin_ips'], true)) {
                throw ApiException::invalid("Danh sách chưa có địa chỉ bạn đang dùng ($mine). Thêm vào để không tự khóa mình ở ngoài.");
            }
        }
        Security::put($data);

        return $this->show($request);
    }

    public function block(Request $request): JsonResponse
    {
        $data = $request->validate(['ip' => 'required|string|ip', 'reason' => 'nullable|string|max:200', 'minutes' => 'nullable|integer|min:1|max:525600']);
        if (IpGuard::key($data['ip']) === IpGuard::key((string) $request->ip())) {
            throw ApiException::invalid('Đây là địa chỉ bạn đang dùng, chặn thì chính bạn không vào được.');
        }
        IpGuard::block($data['ip'], (string) ($data['reason'] ?? ''), $data['minutes'] ?? null);

        return $this->show($request);
    }

    public function unblock(Request $request, int $block): JsonResponse
    {
        if ($ip = DB::table('ip_blocks')->where('id', $block)->value('ip')) {
            RateLimiter::clear("bad:$ip");
            DB::table('ip_blocks')->where('id', $block)->delete();
        }

        return $this->show($request);
    }

    public function endSession(Request $request, int $session): JsonResponse
    {
        Token::query()->where('scope', Token::ADMIN)->whereKey($session)->whereKeyNot($request->attributes->get('token')->id)->delete();

        return $this->show($request);
    }

    /** Khi nghi có người lấy được phiên của khách: mọi app phải đăng nhập lại. */
    public function endAppSessions(Request $request): JsonResponse
    {
        Token::query()->where('scope', Token::APP)->delete();

        return $this->show($request);
    }

    // ---------------------------------------------------------------- xác minh 2 bước
    public function startTwoStep(Request $request): JsonResponse
    {
        $me = $request->attributes->get('account');
        if ($me->totp_secret !== null) {
            throw ApiException::invalid('Xác minh 2 bước đang bật. Tắt trước rồi mới đổi sang điện thoại khác.');
        }
        $me->update(['totp_pending' => $secret = Totp::secret()]);

        return response()->json(['secret' => $secret, 'uri' => 'otpauth://totp/'.rawurlencode("App Shoppe:$me->username").'?'.http_build_query(['secret' => $secret, 'issuer' => 'App Shoppe'], '', '&', PHP_QUERY_RFC3986)]);
    }

    public function enableTwoStep(Request $request): JsonResponse
    {
        $me = $request->attributes->get('account');
        $step = $me->totp_pending ? Totp::match($me->totp_pending, trim((string) $request->input('otp'))) : null;
        if ($step === null) {
            throw ApiException::invalid('Mã không đúng. Mã đổi 30 giây một lần: nhập mã đang hiện, và kiểm tra giờ trên điện thoại đặt tự động.');
        }
        [$codes, $hashes] = Totp::recoveryCodes();
        $me->update(['totp_secret' => $me->totp_pending, 'totp_pending' => null, 'totp_step' => $step, 'recovery_codes' => $hashes]);
        // Phiên khác mở bằng mật khẩu không thôi: cho ra hết
        $me->tokens()->where('scope', Token::ADMIN)->whereKeyNot($request->attributes->get('token')->id)->delete();

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disableTwoStep(Request $request): JsonResponse
    {
        $me = $request->attributes->get('account');
        SessionController::checkOtp($me, (string) $request->input('otp'));
        $me->update(['totp_secret' => null, 'totp_pending' => null, 'recovery_codes' => null]);

        return $me->isStaff() ? response()->json(['two_step' => false]) : $this->show($request);
    }

    // ---------------------------------------------------------------- tự kiểm tra
    private function checks(Request $request): array
    {
        $saved = Setting::all()['vault_check'];
        $print = Vault::fingerprint();
        if ($saved === '') {
            Setting::put(['vault_check' => $saved = $print]);
        }
        $weak = Account::query()->where('plan', 'admin')->whereNull('totp_secret')->pluck('username');
        $check = fn (bool $ok, string $title, string $help) => compact('ok', 'title', 'help');

        return [
            $check($request->secure(), 'Kết nối mã hóa HTTPS', 'Bật SSL cho tên miền trong trang quản lý hosting. App cũng từ chối địa chỉ http.'),
            $check($weak->isEmpty(), 'Mọi tài khoản quản trị bật xác minh 2 bước', 'Chưa bật: '.$weak->implode(', ').'. Lộ mật khẩu là mất toàn quyền. Bật ở tab Xác minh 2 bước.'),
            $check((bool) Security::get('require_signature'), 'App phải ký từng lượt gọi', 'Bật ở tab Chống tấn công. Tắt thì người lấy được token gọi được API từ máy khác.'),
            $check((bool) Security::get('auto_block'), 'Tự chặn nơi gọi sai liên tục', 'Bật ở tab Chống tấn công.'),
            $check(! config('app.debug'), 'Không lộ chi tiết lỗi ra ngoài', 'Đặt APP_DEBUG=false trong file .env.'),
            $check(parse_url(Telegram::baseUrl(), PHP_URL_HOST) === $request->getHost(), 'Địa chỉ máy chủ đã khai đúng', 'Đặt APP_URL='.$request->getSchemeAndHttpHost().' trong file .env, để tin Telegram báo đơn có link mở trang này.'),
            $check(config('shoppe.setup_key') === '', 'Trang cài đặt đã đóng', 'Xóa trống dòng SETUP_KEY= trong file .env.'),
            $check($saved === $print, 'Khóa mã hóa dữ liệu khách còn nguyên', 'File storage/app/khoa-ma-hoa.php đã bị thay. Chép lại file từ bản sao lưu, nếu không họ tên và ghi chú của khách không đọc được.'),
            $check(Vault::private() !== false, 'Chỉ phần mềm đọc được file khóa', 'Đặt quyền 600 cho storage/app/khoa-ma-hoa.php trong trình quản lý file của hosting.'),
            $check(version_compare(PHP_VERSION, '8.3', '>='), 'PHP còn được vá lỗi bảo mật', 'Chọn PHP 8.3 trở lên trong hosting.'),
        ];
    }
}

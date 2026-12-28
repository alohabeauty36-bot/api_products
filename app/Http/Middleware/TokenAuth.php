<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Account;
use App\Models\Token;
use App\Services\RequestSignature;
use Closure;
use Illuminate\Http\Request;

/** token:app cho phần mềm của khách, token:admin cho trang quản trị. Hai loại không dùng lẫn được. */
class TokenAuth
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        $token = Token::find($request->bearerToken(), $scope);
        if (! $token || ($scope === Token::ADMIN && ! $token->account->isAdmin())) {
            throw ApiException::tokenInvalid();
        }
        // Gắn trước khi kiểm tra khóa, hết hạn để nhật ký biết là ai
        $request->attributes->set('token', $token);
        $request->attributes->set('account', $token->account);
        if ($scope === Token::APP) {
            RequestSignature::check($request, (string) $token->device?->public_key);
        }
        $token->account->assertUsable();
        if ($token->account->isStaff()) {
            self::checkStaff($token->account, $request, $scope);
        }
        if (! $request->is('v1/admin/store/waiting')) {      // trang tự hỏi mỗi phút, không tính là đang có người dùng
            $token->touchUsed();
        }

        $device = $token->device;
        if ($device) {
            $version = mb_substr((string) $request->header('X-App-Version', $device->app_version), 0, 20);
            if ($version !== $device->app_version || $device->last_seen->lt(now()->subMinutes(10))) {
                $device->update(['last_seen' => now(), 'app_version' => $version]);
            }
        }

        return $next($request);
    }

    /** Nhân viên chỉ gọi được API trong quyền của mình. Đọc lại mỗi lượt nên đổi quyền có hiệu lực ngay. */
    public static function checkStaff(Account $account, Request $request, string $scope): void
    {
        if ($scope === Token::APP) {
            throw new ApiException(403, 'ACCOUNT_LOCKED', 'Tài khoản nhân viên chỉ dùng cho trang quản trị, không dùng cho phần mềm này. Đăng nhập bằng tài khoản khác.');
        }
        $access = config('admin_access');
        $allow = array_merge($access['any'], ...array_map(fn ($p) => $access['permissions'][$p]['allow'] ?? [], $account->permissions));
        $path = substr($request->route()->uri(), strlen('v1/admin/'));
        if (! array_intersect(["{$request->method()} $path", "* $path"], $allow)) {
            throw new ApiException(403, 'NO_PERMISSION', 'Tài khoản của bạn chưa được cấp quyền làm việc này. Nhờ chủ cửa hàng cấp thêm quyền trong mục Tài khoản.');
        }
    }
}

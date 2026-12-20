<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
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
        $token->touchUsed();

        $device = $token->device;
        if ($device) {
            $version = mb_substr((string) $request->header('X-App-Version', $device->app_version), 0, 20);
            if ($version !== $device->app_version || $device->last_seen->lt(now()->subMinutes(10))) {
                $device->update(['last_seen' => now(), 'app_version' => $version]);
            }
        }

        return $next($request);
    }
}

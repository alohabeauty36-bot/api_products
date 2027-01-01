<?php

namespace App\Services;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Kiểm tra ID token của nút Đăng nhập với Google (developers.google.com/identity/gsi/web/guides/verify-google-id-token):
 * chữ ký RS256 theo chứng chỉ của Google, đúng Client ID của cửa hàng, đúng nơi cấp, còn hạn. Không cần Client Secret.
 */
class GoogleLogin
{
    private const CERTS = 'https://www.googleapis.com/oauth2/v1/certs';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** Đồng hồ hosting lệch tối đa bấy nhiêu giây. */
    private const SKEW = 60;

    /** @return array{sub: string, name: string} */
    public static function verify(string $token): array
    {
        $client = Store::config()['google_client_id'];
        if ($client === '') {
            throw new ApiException(503, 'GOOGLE_LOGIN_OFF', 'Cửa hàng chưa mở đăng nhập bằng Google. Bạn vẫn mua hàng được mà không cần đăng nhập.');
        }
        $parts = explode('.', $token);
        [$head, $body, $sign] = array_map(fn ($p) => (string) base64_decode(strtr($p, '-_', '+/'), true), array_pad($parts, 3, ''));
        $head = json_decode($head, true);
        $info = json_decode($body, true);
        $now = now()->timestamp;
        $ok = count($parts) === 3 && is_array($head) && is_array($info) && ($head['alg'] ?? '') === 'RS256' && is_string($head['kid'] ?? null)
            && ($cert = self::cert($head['kid'])) !== null && openssl_verify("$parts[0].$parts[1]", $sign, $cert, OPENSSL_ALGO_SHA256) === 1
            && ($info['aud'] ?? null) === $client && in_array($info['iss'] ?? null, self::ISSUERS, true)
            && (int) ($info['exp'] ?? 0) > $now - self::SKEW && (int) ($info['iat'] ?? PHP_INT_MAX) < $now + self::SKEW
            && is_string($info['sub'] ?? null) && $info['sub'] !== '';
        if (! $ok) {
            throw new ApiException(401, 'GOOGLE_LOGIN_FAILED', 'Chưa xác nhận được tài khoản Google của bạn. Tải lại trang rồi đăng nhập lần nữa.');
        }

        return ['sub' => $info['sub'], 'name' => mb_substr(trim((string) ($info['name'] ?? '')), 0, 100)];
    }

    /** Google đổi chứng chỉ vài ngày một lần, nên gặp mã lạ thì hỏi lại, nhiều nhất mỗi phút một lần. */
    private static function cert(string $kid): ?string
    {
        $certs = Cache::get('google-certs', []);
        if (! isset($certs[$kid]) && Cache::add('google-certs-ask', 1, 60)) {
            try {
                $certs = Http::timeout(15)->get(self::CERTS)->throw()->json();
                Cache::put('google-certs', $certs, 21600);
            } catch (Throwable $e) {
                Cache::forget('google-certs-ask');
                report($e);
                throw new ApiException(503, 'GOOGLE_UNREACHABLE', 'Chưa hỏi được Google nên chưa đăng nhập được. Chờ một phút rồi thử lại.');
            }
        }

        return $certs[$kid] ?? null;
    }
}

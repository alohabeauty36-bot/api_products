<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Chữ ký của từng lượt gọi (ECDSA P-256). Khóa riêng chỉ nằm trên máy khách nên lấy được token, hay cả database, cũng
 * không gọi được API. Mỗi lượt có giờ và mã dùng một lần nên chép lại gói tin cũng vô dụng. Cách ký: docs/API.md.
 */
class RequestSignature
{
    private const WINDOW = 300;

    /** @param string $key khóa công khai dạng base64 DER, '' = máy chưa đăng ký khóa */
    public static function check(Request $request, string $key): void
    {
        $signature = (string) $request->header('X-Signature');
        if ($signature === '' || $key === '') {
            if (Security::get('require_signature')) {
                throw new ApiException(426, 'APP_OUTDATED', 'Bản app này chưa có lớp bảo mật mới. Hãy cài bản mới rồi đăng nhập lại.', ['url' => Setting::all()['app_url']]);
            }

            return;
        }
        $time = (string) $request->header('X-Timestamp');
        $nonce = (string) $request->header('X-Nonce');
        if (! ctype_digit($time) || ! preg_match('/^[0-9a-f]{32}$/', $nonce)) {
            throw self::invalid();
        }
        if (abs(time() - (int) $time) > self::WINDOW) {
            throw new ApiException(401, 'CLOCK_SKEW', 'Đồng hồ máy tính đang sai giờ. Chỉnh lại giờ rồi thử lại.', ['server_time' => time()]);
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n").'-----END PUBLIC KEY-----';
        if (@openssl_verify(self::text($request, $time, $nonce), (string) base64_decode($signature, true), $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw self::invalid();
        }
        if (! DB::table('request_nonces')->insertOrIgnore(['nonce' => sha1($key.$nonce), 'created_at' => now()])) {
            throw new ApiException(401, 'REQUEST_REPLAYED', 'Lượt gọi này đã được dùng. Hãy thử lại.');
        }
    }

    private static function text(Request $request, string $time, string $nonce): string
    {
        $uri = (string) $request->server('REQUEST_URI');
        $query = str_contains($uri, '?') ? substr($uri, strpos($uri, '?') + 1) : '';

        return implode("\n", [$request->getRealMethod(), substr('/'.$request->path(), 3), $query, $time, $nonce, hash('sha256', $request->getContent())]);
    }

    /** Khóa công khai hợp lệ: đúng loại EC P-256. */
    public static function validKey(string $key): bool
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n").'-----END PUBLIC KEY-----';
        $info = strlen($key) <= 300 && ($k = @openssl_pkey_get_public($pem)) ? openssl_pkey_get_details($k) : null;

        return ($info['ec']['curve_name'] ?? '') === 'prime256v1';
    }

    private static function invalid(): ApiException
    {
        return new ApiException(401, 'SIGNATURE_INVALID', 'Máy này chưa được xác nhận. Hãy đăng nhập lại.');
    }
}

<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Tài khoản dịch vụ Google: máy chủ tự đăng nhập Google để đọc thư mục VIP riêng tư.
 * File JSON lưu mã hóa trong bảng settings (Vault), không ghi vào log.
 */
final class GoogleAccount
{
    private const SCOPE = 'https://www.googleapis.com/auth/drive.readonly';

    private function __construct(public readonly string $email, private readonly string $key, private readonly string $tokenUrl) {}

    /** Đọc file JSON tải từ Google Cloud. Sai thì báo cách lấy đúng file. */
    public static function parse(string $json): self
    {
        $d = json_decode($json, true);
        $wrong = 'File không phải khóa tài khoản dịch vụ. Trên Google Cloud vào IAM → Service Accounts → chọn tài khoản → Keys → Add key → JSON.';
        if (! is_array($d) || ($d['type'] ?? '') !== 'service_account' || ! is_string($d['client_email'] ?? null) || ! is_string($d['private_key'] ?? null)) {
            throw ApiException::invalid($wrong);
        }
        if (! filter_var($d['client_email'], FILTER_VALIDATE_EMAIL) || openssl_pkey_get_private($d['private_key']) === false) {
            throw ApiException::invalid($wrong);
        }

        return new self($d['client_email'], $d['private_key'], config('shoppe.google_token_url'));
    }

    public static function saved(): ?self
    {
        $stored = Setting::all()['google_sa'];
        if ($stored === '') {
            return null;
        }
        try {
            return self::parse(Vault::open($stored));
        } catch (ApiException) {
            return null;        // file khóa mã hóa bị mất: coi như chưa cài, trang quản trị báo cài lại
        }
    }

    public static function require(): self
    {
        return self::saved() ?? throw new ApiException(503, 'DRIVE_ERROR',
            'Máy chủ chưa có tài khoản dịch vụ Google cho kho VIP. Vào Hệ thống → Google Drive để cài.');
    }

    public function token(): string
    {
        $cache = 'google.sa.'.sha1($this->email.$this->key);
        $saved = Cache::get($cache);
        if (is_string($saved)) {
            return $saved;
        }
        $now = time();
        $part = fn (array $v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
        $input = $part(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$part(['iss' => $this->email, 'scope' => self::SCOPE,
            'aud' => $this->tokenUrl, 'iat' => $now, 'exp' => $now + 3600]);
        openssl_sign($input, $sig, $this->key, OPENSSL_ALGO_SHA256);
        try {
            $res = Http::asForm()->acceptJson()->timeout(20)->post($this->tokenUrl, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $input.'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '='),
            ]);
        } catch (ConnectionException) {
            throw new ApiException(502, 'DRIVE_ERROR', 'Không kết nối được Google. Thử lại sau ít phút.');
        }
        $token = $res->json('access_token');
        if ($res->failed() || ! is_string($token)) {
            throw new ApiException(502, 'DRIVE_ERROR', 'Google không nhận tài khoản dịch vụ ('.($res->json('error_description') ?? $res->status())
                .'). Khóa có thể đã bị xóa trên Google Cloud: tạo khóa JSON mới rồi cài lại.');
        }
        Cache::put($cache, $token, max(60, (int) $res->json('expires_in', 3600) - 300));

        return $token;
    }

    /** Gọi Drive bằng tài khoản này. stream = true để chuyển file sang khách mà không giữ cả file trong bộ nhớ. */
    public function get(string $url, array $query = [], bool $stream = false, int $timeout = 20): Response
    {
        try {
            return Http::withToken($this->token())->withOptions(['stream' => $stream])->timeout($timeout)->get($url, $query);
        } catch (ConnectionException) {
            throw new ApiException(502, 'DRIVE_ERROR', 'Không kết nối được Google Drive. Thử lại sau ít phút.');
        }
    }
}

<?php

namespace Tests;

use App\Models\Account;
use App\Models\Batch;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\Token;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Khóa riêng của từng máy thử, và máy của từng token: gọi API app thì tự ký như app thật. */
    private array $keys = [];

    private array $tokenDevice = [];

    protected bool $sign = true;

    protected function key(string $device): \OpenSSLAsymmetricKey
    {
        return $this->keys[$device] ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    protected function publicKey(string $device): string
    {
        return str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', openssl_pkey_get_details($this->key($device))['key']);
    }

    protected function signature(string $device, string $method, string $uri, string $body, ?int $time = null, ?string $nonce = null): array
    {
        [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
        $time ??= time();
        $nonce ??= bin2hex(random_bytes(16));
        openssl_sign(implode("\n", [$method, substr($path, 3), $query, $time, $nonce, hash('sha256', $body)]), $sig, $this->key($device), OPENSSL_ALGO_SHA256);

        return ['X-Timestamp' => (string) $time, 'X-Nonce' => $nonce, 'X-Signature' => base64_encode($sig)];
    }

    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $auth = $headers['Authorization'] ?? $this->defaultHeaders['Authorization'] ?? '';
        $device = $data['device_id'] ?? $this->tokenDevice[substr($auth, 7)] ?? null;
        if ($this->sign && is_string($device) && str_starts_with($uri, '/v1/') && ! str_starts_with($uri, '/v1/admin')) {
            $data += $uri === '/v1/auth/login' ? ['public_key' => $this->publicKey($device)] : [];
            $headers += $this->signature($device, $method, $uri, json_encode($data, $options));
        }
        $res = parent::json($method, $uri, $data, $headers, $options);
        if ($uri === '/v1/auth/login' && is_string($token = $res->json('token'))) {
            $this->tokenDevice[$token] = $device;
        }

        return $res;
    }

    protected function account(string $username = 'thuong', string $plan = 'standard', array $with = []): Account
    {
        $p = config("shoppe.plans.$plan");

        return Account::query()->create(array_merge(['username' => $username, 'full_name' => 'Nguyễn Văn An',
            'plan' => $plan, 'password_hash' => Hash::make('demo1234'), 'max_shops' => $p['max_shops'],
            'max_devices' => $p['max_devices'], 'expires_at' => $plan === 'admin' ? null : now()->addDays(30)], $with));
    }

    protected function product(string $id = 'tra-hoa-cuc', int $contents = 4, int $covers = 4, int $images = 24, int $videos = 5): Product
    {
        Batch::query()->firstOrCreate(['id' => '2026-12'], ['name' => 'Đợt tháng 12/2026']);
        $product = Product::query()->create(['id' => $id, 'batch_id' => '2026-12', 'weight' => '100 g',
            'price' => 125000, 'stock' => 100, 'brand' => 'Trà Mộc Tâm', 'product_line' => 'Trà']);
        for ($i = 0; $i < $contents; $i++) {
            $product->contents()->create(['batch_id' => '2026-12', 'position' => $i, 'name' => "Trà hoa cúc số $i", 'description' => "Mô tả $i"]);
        }
        foreach (array_combine(ProductMedia::KINDS, [$covers, $images, $videos]) as $kind => $n) {
            for ($i = 1; $i <= $n; $i++) {
                $product->media()->create(['kind' => $kind, 'source' => 'manual', 'media_key' => "$id-$kind-$i",
                    'name' => "$kind-$i", 'url' => "https://anh.vn/$id/$kind-$i", 'position' => $i]);
            }
        }

        return $product;
    }

    protected function login(string $username = 'thuong', string $device = 'may-1', string $password = 'demo1234', string $version = '0.18.0'): TestResponse
    {
        return $this->postJson('/v1/auth/login', ['username' => $username, 'password' => $password,
            'device_id' => $device, 'device_name' => 'PC', 'app_version' => $version]);
    }

    protected function assertApiError(TestResponse $res, int $status, string $code): void
    {
        $res->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->assertNotSame('', $res->json('error.message'));
    }

    protected function adminHeaders(): array
    {
        $admin = Account::query()->firstWhere('username', 'chu') ?? $this->account('chu', 'admin');

        return ['Authorization' => 'Bearer '.Token::issue($admin, Token::ADMIN)];
    }
}

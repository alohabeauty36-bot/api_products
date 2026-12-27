<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Models\StoreOrder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Bán lẻ qua Zalo Mini App: cài đặt cửa hàng, phiên người mua, nối Checkout SDK của Zalo.
 * Tách khỏi Payment, là phần thu tiền gia hạn App Shoppe.
 */
class Store
{
    public const DEFAULTS = ['enabled' => false, 'name' => '', 'logo' => '', 'phone' => '', 'shipping_fee' => 0, 'point_spend' => 0, 'bank_bin' => '', 'account_no' => '',
        'account_name' => '', 'app_id' => '', 'app_secret' => '', 'private_key' => '', 'sandbox' => false,
        'test_login' => null];

    /** Lưu mã hóa, không gửi ra trang quản trị. */
    public const SECRETS = ['app_secret', 'private_key'];

    private const ZALO_PAY = 'https://payment-mini.zalo.me/api/transaction';

    private const TOKEN_DAYS = 7;

    public static function config(): array
    {
        $saved = json_decode(Setting::all()['store_json'], true) ?: [];
        foreach (self::SECRETS as $key) {
            $saved[$key] = Vault::open($saved[$key] ?? '');
        }

        return array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
    }

    public static function save(array $values): void
    {
        $config = array_merge(self::config(), array_intersect_key($values, self::DEFAULTS));
        foreach (self::SECRETS as $key) {
            $config[$key] = Vault::seal($config[$key]);
        }
        Setting::put(['store_json' => json_encode($config, JSON_UNESCAPED_UNICODE)]);
    }

    /** Người mua mở được cửa hàng: đã bật. Thiếu thông tin thì trang quản trị không cho bật. */
    public static function open(): array
    {
        $config = self::config();
        if (! $config['enabled']) {
            throw new ApiException(503, 'STORE_CLOSED', 'Cửa hàng đang tạm nghỉ. Bạn quay lại sau nhé.');
        }

        return $config;
    }

    /**
     * Máy của người phát triển: gọi thẳng từ chính máy này bằng tên máy cục bộ, không qua proxy.
     * Trên hosting luôn sai, nên access token thử không tạo và không dùng được ở đó.
     */
    public static function onDevMachine(): bool
    {
        $request = request();
        $host = strtolower(preg_replace('/:\d+$/', '', (string) $request->server('HTTP_HOST')));

        return in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true) && ! $request->headers->has('X-Forwarded-For')
            && (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.test'));
    }

    /** Access token thử thay cho Zalo khi chạy trên máy. Mỗi token là một khách mới; chỉ lưu mã băm nên chỉ xem được lúc tạo. */
    public static function createTestToken(): string
    {
        if (! self::onDevMachine()) {
            throw ApiException::invalid('Access token thử chỉ tạo được khi mở trang quản trị ngay trên máy chạy máy chủ, ví dụ http://127.0.0.1:8000/quan-tri.');
        }
        $token = Str::random(200);
        // Mã khách dạng số dài như Zalo trả về. Bắt đầu bằng 0 để không trùng khách thật
        self::save(['test_login' => ['hash' => hash('sha256', $token), 'id' => '0'.random_int(10 ** 17, 10 ** 18 - 1)]]);

        return $token;
    }

    /** Hỏi Zalo mã truy cập này của ai, trả phiên cho Mini App. */
    public static function login(string $accessToken): string
    {
        ['app_secret' => $secret, 'test_login' => $test] = self::config();
        try {
            $id = $test && hash_equals($test['hash'], hash('sha256', $accessToken)) && self::onDevMachine() ? $test['id'] : Http::timeout(15)->withHeaders(['access_token' => $accessToken, 'appsecret_proof' => hash_hmac('sha256', $accessToken, $secret)])
                ->get('https://graph.zalo.me/v2.0/me', ['fields' => 'id'])->json('id');
        } catch (Throwable $e) {
            report($e);
            $id = null;
        }
        if (! is_string($id) || ! preg_match('/^\d{1,64}$/', $id)) {
            throw new ApiException(401, 'ZALO_LOGIN_FAILED', 'Chưa xác nhận được tài khoản Zalo của bạn. Đóng ứng dụng, mở lại rồi thử lần nữa.');
        }
        $body = $id.'.'.now()->addDays(self::TOKEN_DAYS)->timestamp;

        return "$body.".self::sign("store|$body", $secret);
    }

    /** Mã Zalo của người mua. Phiên tự chứa chữ ký nên không cần bảng riêng; đổi App Secret là mọi phiên hết hiệu lực. */
    public static function buyer(?string $token): string
    {
        [$id, $until, $sign] = array_pad(explode('.', (string) $token, 3), 3, '');
        $secret = self::config()['app_secret'];
        if ($secret === '' || ! hash_equals(self::sign("store|$id.$until", $secret), $sign) || (int) $until < now()->timestamp) {
            throw ApiException::tokenInvalid();
        }

        return $id;
    }

    /** Tham số cho CheckoutSDK.createOrder. method là chuỗi JSON nên khách chỉ thấy đúng cách đã chọn. */
    public static function checkout(StoreOrder $order): array
    {
        $config = self::config();
        $json = fn (array $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);      // giống JSON.stringify, khác là sai mac
        $out = ['amount' => $order->total, 'desc' => 'Đơn hàng '.$order->code(), 'extradata' => $json(['order' => $order->code()]),
            'item' => array_map(fn ($i) => ['id' => $i['product_id'], 'quantity' => $i['quantity'], 'amount' => $i['price'] * $i['quantity']], $order->items),
            'method' => $json(['id' => strtoupper($order->method).($config['sandbox'] ? '_SANDBOX' : ''), 'isCustom' => false])];

        return $out + ['mac' => self::sign(self::line(['item' => $json($out['item'])] + $out), $config['private_key'])];
    }

    /** Thông tin chuyển khoản của một đơn, kèm mã VietQR. */
    public static function bank(StoreOrder $order): array
    {
        $config = self::config();

        return ['bank' => Payment::BANKS[$config['bank_bin']], 'account_no' => $config['account_no'], 'account_name' => $config['account_name'],
            'content' => $order->code(), 'qr' => Payment::vietQr($config, $order->total, $order->code())];
    }

    /** Zalo báo khách đã chọn COD hoặc chuyển khoản. Gói tin không có mã đơn của mình nên phải hỏi lại Zalo. */
    public static function notify(array $data, string $mac): bool
    {
        $config = self::config();
        $data = array_map(strval(...), $data);
        if ($config['private_key'] === '' || $data['appId'] !== $config['app_id']
            || ! hash_equals(self::sign("appId={$data['appId']}&orderId={$data['orderId']}&method={$data['method']}", $config['private_key']), $mac)) {
            return false;
        }
        try {
            $ask = ['appId' => $data['appId'], 'orderId' => $data['orderId']];
            $res = Http::timeout(15)->get(self::ZALO_PAY.'/get-status', $ask + ['mac' => self::sign(self::line($ask)."&privateKey={$config['private_key']}", $config['private_key'])]);
            $info = $res->json('data') ?? $res->json();
            $extra = json_decode(rawurldecode((string) ($info['extradata'] ?? '')), true);
            $saved = StoreOrder::query()->whereKey(StoreOrder::idFrom((string) ($extra['order'] ?? '')))->where('total', (int) ($info['amount'] ?? 0))
                ->update(['zalo_order_id' => $data['orderId']]);
            if (! $saved) {
                throw new RuntimeException("Zalo báo giao dịch {$data['orderId']} nhưng không khớp đơn nào.");
            }
        } catch (Throwable $e) {
            report($e);     // đơn đã có sẵn, nhân viên vẫn xử lý được nên không chặn khách
        }

        return true;
    }

    /** Báo Zalo kết quả nhân viên đã xác nhận: 1 đã thu tiền, 2 đã hoàn, -1 đã hủy. Trả câu cần nhắc nhân viên, '' = xong. */
    public static function tellZalo(StoreOrder $order, int $result): string
    {
        $todo = 'Đã lưu, nhưng chưa báo được cho Zalo. Mở trang quản lý Mini App, mục Checkout SDK, để cập nhật giao dịch này.';
        if ($order->zalo_order_id === '') {
            return $todo;
        }
        $config = self::config();
        $data = ['appId' => $config['app_id'], 'orderId' => $order->zalo_order_id, 'resultCode' => $result];
        try {
            $err = Http::timeout(15)->post(self::ZALO_PAY."/{$config['app_id']}/$order->method-callback-payment",
                $data + ['mac' => self::sign(self::line($data)."&privateKey={$config['private_key']}", $config['private_key'])])->json('err');

            return $err === 0 ? '' : $todo;
        } catch (Throwable $e) {
            report($e);

            return $todo;
        }
    }

    /** khóa=giá trị nối bằng &, xếp theo bảng chữ cái. */
    private static function line(array $data): string
    {
        ksort($data);

        return implode('&', array_map(fn ($k) => "$k=$data[$k]", array_keys($data)));
    }

    private static function sign(string $text, string $key): string
    {
        return hash_hmac('sha256', $text, $key);
    }
}

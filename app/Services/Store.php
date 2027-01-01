<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting;
use App\Models\StoreOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Bán lẻ qua Zalo Mini App và website: cài đặt cửa hàng, phiên người mua, nối Checkout SDK của Zalo.
 * Tách khỏi Payment, là phần thu tiền gia hạn App Shoppe.
 */
class Store
{
    public const DEFAULTS = ['enabled' => false, 'name' => '', 'logo' => '', 'phone' => '', 'shipping_fee' => 0, 'point_spend' => 0, 'bank_bin' => '', 'account_no' => '',
        'account_name' => '', 'app_id' => '', 'app_secret' => '', 'private_key' => '', 'sandbox' => false,
        'free_ship_from' => 0, 'shipping_zones' => [],      // [{name, fee, provinces: [mã tỉnh]}]; nơi khác tính theo shipping_fee
        'first_discount' => 0, 'first_min' => 0,            // giảm cho đơn đầu tiên khi tiền hàng đạt first_min, 0 = không có
        'thanks_discount' => 0, 'thanks_min' => 0, 'thanks_days' => 30,     // mã tặng khách sau khi nhận hàng, thanks_discount 0 = không tặng
        'wheel_on' => false, 'wheel_prizes' => [], 'wheel_days' => 30, 'wheel_budget' => 0,     // vòng quay: [{discount, min_goods, rate}], hạn dùng mã, mức chi mỗi tháng
        'referral_points' => 0, 'referral_min' => 0,        // điểm cho cả người giới thiệu và bạn được giới thiệu, 0 = không có
        'silver_from' => 0, 'silver_bonus' => 0, 'gold_from' => 0, 'gold_bonus' => 0,     // hạng thành viên: tiền hàng đã mua, phần trăm điểm cộng thêm; 0 = không có hạng
        'hold_hours' => 0,                                  // đơn chuyển khoản chưa trả tiền quá số giờ này thì tự hủy, 0 = không
        'low_stock' => 5, 'auto_confirm' => false, 'telegram_token' => '', 'telegram_chat' => '',
        'zalo_on' => false, 'zalo_app_id' => '', 'zalo_confirmed_id' => '', 'zalo_shipping_id' => '',     // nhắn Zalo cho khách (ZaloMessage)
        'web_url' => '', 'google_client_id' => '',          // website bán hàng (StoreWeb): địa chỉ web được gọi API từ trình duyệt, Client ID để đăng nhập Google
        'test_login' => null];

    /** Lưu mã hóa, không gửi ra trang quản trị. */
    public const SECRETS = ['app_secret', 'private_key', 'telegram_token'];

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

    /** Mã ngẫu nhiên khách đọc và gõ được: không có 0, O, 1, I, L. */
    public static function randomCode(int $length): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        return implode('', array_map(fn () => $letters[random_int(0, strlen($letters) - 1)], range(1, $length)));
    }

    /** Phí giao của một đơn. goods: tiền hàng sau khi trừ voucher. Khu vực trống hoặc lạ thì tính mức chung. */
    public static function shippingFee(array $config, int $goods, string $zone = ''): int
    {
        if ($config['free_ship_from'] > 0 && $goods >= $config['free_ship_from']) {
            return 0;
        }

        return (int) (collect($config['shipping_zones'])->firstWhere('name', $zone)['fee'] ?? $config['shipping_fee']);
    }

    /** Khu vực giao của một tỉnh thành, trống là nơi khác. null: cửa hàng chưa xếp tỉnh thành cho các khu vực, khách còn phải tự chọn. */
    public static function zoneOf(array $config, string $province): ?string
    {
        $zones = collect($config['shipping_zones']);
        if ($zones->contains(fn ($z) => empty($z['provinces']))) {
            return null;
        }

        return $zones->first(fn ($z) => in_array($province, $z['provinces'], true))['name'] ?? '';
    }

    /** Ưu đãi đơn đầu tiên để Mini App quảng cáo, null là cửa hàng không bật. */
    public static function firstOrder(): ?array
    {
        ['first_discount' => $discount, 'first_min' => $min] = self::config();

        return $discount > 0 ? ['discount' => $discount, 'min_goods' => $min] : null;
    }

    /** Đơn chuyển khoản mới đặt, quá giờ giữ hàng mà chưa có tiền. Tiền đã về nhưng sai số, đang chờ xử lý tay, thì không tính là quá giờ. */
    public static function overdue(int $hours): Builder
    {
        return StoreOrder::query()->whereNotIn('code', StorePayment::unmatchedCodes())->where(['status' => 'new', 'method' => 'bank', 'payment' => 'unpaid'])->where('created_at', '<', now()->subHours($hours));
    }

    /**
     * Tự hủy đơn quá giờ để trả hàng về kho. Hosting có thể không đặt Cron Job nên chạy ké các lượt gọi khác, 5 phút một lần.
     */
    public static function expireOrders(): void
    {
        $hours = self::config()['hold_hours'];
        if (! $hours || ! Cache::add('store-expire', 1, 300)) {
            return;
        }
        foreach (self::overdue($hours)->orderBy('id')->limit(20)->pluck('id') as $id) {
            $order = DB::transaction(function () use ($id, $hours) {
                StoreOrder::query()->whereKey($id)->lockForUpdate()->first('id');      // khóa trước rồi mới xét, để thấy khoản tiền vừa về
                $order = self::overdue($hours)->lockForUpdate()->find($id);
                $order?->cancel('Tự động', "Quá $hours giờ chưa nhận được chuyển khoản");
                $order?->save();

                return $order;
            }, 3);
            if ($order && $order->zalo_order_id !== '') {
                self::tellZalo($order, -1);
            }
        }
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

    /** Mã của người mua: mã Zalo, hoặc mã khách của phiên web. Phiên Zalo tự chứa chữ ký nên không cần bảng riêng; đổi App Secret là mọi phiên Zalo hết hiệu lực. */
    public static function buyer(?string $token): string
    {
        if (StoreWeb::isToken($token)) {
            return StoreWeb::account($token)->buyer;
        }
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
        $out = ['amount' => $order->total, 'desc' => 'Đơn hàng '.$order->code, 'extradata' => $json(['order' => $order->code]),
            'item' => array_map(fn ($i) => ['id' => $i['product_id'].(isset($i['variant_id']) ? "-{$i['variant_id']}" : ''), 'quantity' => $i['quantity'], 'amount' => $i['price'] * $i['quantity']], $order->items),
            'method' => $json(['id' => strtoupper($order->method).($config['sandbox'] ? '_SANDBOX' : ''), 'isCustom' => false])];

        return $out + ['mac' => self::sign(self::line(['item' => $json($out['item'])] + $out), $config['private_key'])];
    }

    /** Thông tin chuyển khoản của một đơn, kèm mã VietQR. */
    public static function bank(StoreOrder $order): array
    {
        $config = self::config();

        return ['bank' => Payment::BANKS[$config['bank_bin']], 'account_no' => $config['account_no'], 'account_name' => $config['account_name'],
            'content' => $order->code, 'qr' => Payment::vietQr($config, $order->total, $order->code)];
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
            $saved = StoreOrder::query()->where('code', (string) ($extra['order'] ?? ''))->where('total', (int) ($info['amount'] ?? 0))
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
        if ($order->source === 'web') {
            return '';      // đơn web không đi qua Checkout SDK
        }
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

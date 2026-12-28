<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Services\Payment;
use App\Services\Store;
use App\Services\StorePayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SePay báo giao dịch ngân hàng về (webhook). Cài ở my.sepay.vn: xem README.md, mục Tự gia hạn bằng chuyển khoản. */
class PaymentWebhookController
{
    public function sepay(Request $request): JsonResponse
    {
        $config = Payment::config();
        $key = $config['webhook_key'];
        $auth = (string) $request->header('Authorization');
        if ($key === '' || ! str_starts_with($auth, 'Apikey ') || ! hash_equals($key, substr($auth, 7))) {
            throw new ApiException(401, 'WEBHOOK_KEY_INVALID', 'Sai khóa webhook. Chép lại khóa ở trang quản trị, mục Doanh thu, tab Cài đặt thanh toán, dán vào ô API Key của webhook trên SePay.');
        }
        $data = $request->validate([
            'id' => 'required', 'transferType' => 'required|string', 'transferAmount' => 'required|integer|min:0',
            'content' => 'nullable|string', 'code' => 'nullable|string', 'referenceCode' => 'nullable|string',
            'transactionDate' => 'nullable|string', 'accountNumber' => 'nullable|string',
        ]);
        // Nội dung gốc đứng trước: SePay đặt độ dài hậu tố ngắn hơn mã đơn thì trường code có thể bị cắt cụt
        $content = trim(($data['content'] ?? '').' '.($data['code'] ?? ''));
        $account = (string) ($data['accountNumber'] ?? '');
        $store = Store::config();
        $renewal = $account === '' || $account === $config['account_no'];
        $retail = $store['auto_confirm'] && ($account === '' || $account === $store['account_no']);
        // Tiền ra, hoặc tiền vào tài khoản khác cùng nối SePay: báo nhận để SePay không gửi lại, không ghi
        if ($data['transferType'] !== 'in' || ! ($renewal || $retail)) {
            return response()->json(['success' => true, 'status' => 'skipped']);
        }
        // Hai phần chung một tài khoản ngân hàng thì phân biệt bằng mã đơn DH...
        $service = $retail && (! $renewal || StorePayment::orderCode($content) !== '') ? StorePayment::class : Payment::class;
        $result = $service::receive((string) $data['id'], (int) $data['transferAmount'], $content,
            (string) ($data['referenceCode'] ?? ''), (string) ($data['transactionDate'] ?? ''));

        return response()->json(['success' => true] + $result);
    }
}

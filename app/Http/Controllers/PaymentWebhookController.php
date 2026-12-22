<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Services\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SePay báo giao dịch ngân hàng về (webhook). Cài ở my.sepay.vn: xem README.md, mục Tự gia hạn bằng chuyển khoản. */
class PaymentWebhookController
{
    public function sepay(Request $request): JsonResponse
    {
        $key = Payment::config()['webhook_key'];
        $auth = (string) $request->header('Authorization');
        if ($key === '' || ! str_starts_with($auth, 'Apikey ') || ! hash_equals($key, substr($auth, 7))) {
            throw new ApiException(401, 'WEBHOOK_KEY_INVALID', 'Sai khóa webhook. Chép lại khóa ở trang quản trị, mục Doanh thu, tab Cài đặt thanh toán, dán vào ô API Key của webhook trên SePay.');
        }
        $data = $request->validate([
            'id' => 'required', 'transferType' => 'required|string', 'transferAmount' => 'required|integer|min:0',
            'content' => 'nullable|string', 'code' => 'nullable|string', 'referenceCode' => 'nullable|string',
            'transactionDate' => 'nullable|string', 'accountNumber' => 'nullable|string',
        ]);
        $config = Payment::config();
        // Tiền ra, hoặc tiền vào tài khoản khác cùng nối SePay: báo nhận để SePay không gửi lại, không ghi
        if ($data['transferType'] !== 'in' || (($data['accountNumber'] ?? '') !== '' && $data['accountNumber'] !== $config['account_no'])) {
            return response()->json(['success' => true, 'status' => 'skipped']);
        }
        $content = trim(($data['code'] ?? '').' '.($data['content'] ?? ''));
        $result = Payment::receive((string) $data['id'], (int) $data['transferAmount'], $content,
            (string) ($data['referenceCode'] ?? ''), (string) ($data['transactionDate'] ?? ''));

        return response()->json(['success' => true] + $result, 200);
    }
}

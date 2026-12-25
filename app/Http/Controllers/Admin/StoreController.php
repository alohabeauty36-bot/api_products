<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\StoreOrder;
use App\Services\Payment;
use App\Services\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Bán lẻ: nhân viên xác nhận đơn và tiền, giá và tồn kho bán lẻ, cài đặt cửa hàng. */
class StoreController
{
    private const PER_PAGE = 50;

    public function orders(Request $request): JsonResponse
    {
        $status = (string) $request->query('status');
        $q = trim((string) $request->query('q'));
        $page = StoreOrder::query()->when(isset(StoreOrder::STATUSES[$status]), fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->whereKey(StoreOrder::idFrom(ctype_digit($q) ? "DH$q" : $q)))
            ->orderByDesc('id')->paginate(self::PER_PAGE);
        $counts = StoreOrder::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['page' => $page->currentPage(), 'total_pages' => $page->lastPage(), 'total' => $page->total(),
            'counts' => ['total' => (int) $counts->sum()] + array_map(fn ($s) => (int) ($counts[$s] ?? 0), array_combine(array_keys(StoreOrder::STATUSES), array_keys(StoreOrder::STATUSES))),
            'items' => collect($page->items())->map($this->row(...))->all()]);
    }

    /** Nhân viên đổi trạng thái đơn hoặc xác nhận tiền. Hủy đơn thì trả hàng về kho. */
    public function updateOrder(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(array_keys(StoreOrder::STATUSES))], 'payment' => ['sometimes', Rule::in(['paid', 'refunded'])]]);
        [$order, $tell] = DB::transaction(function () use ($order, $data) {
            $order = StoreOrder::query()->lockForUpdate()->findOrFail($order);
            $tell = null;
            if (isset($data['payment']) && $data['payment'] !== $order->payment) {
                if ($order->payment !== ($data['payment'] === 'paid' ? 'unpaid' : 'paid') || ($data['payment'] === 'paid' && $order->status === 'canceled')) {
                    throw ApiException::invalid('Đơn này vừa được người khác xử lý. Đóng cửa sổ rồi mở lại đơn để xem.');
                }
                $order->payment = $data['payment'];
                $tell = $data['payment'] === 'paid' ? 1 : 2;
            }
            if (isset($data['status']) && $data['status'] !== $order->status) {
                if ($order->status === 'canceled') {
                    throw ApiException::invalid('Đơn đã hủy và hàng đã trả về kho nên không mở lại được. Nhờ khách đặt đơn mới.');
                }
                $order->status = $data['status'];
                if ($order->status === 'canceled') {
                    foreach ($order->items as $i) {
                        DB::table('store_products')->where('product_id', $i['product_id'])->increment('stock', $i['quantity']);
                    }
                    $tell ??= $order->payment === 'unpaid' ? -1 : null;
                }
            }
            $order->save();

            return [$order, $tell];
        });

        return response()->json($this->row($order) + ['warning' => $tell === null ? '' : Store::tellZalo($order, $tell)]);
    }

    private function row(StoreOrder $order): array
    {
        return ['id' => $order->id, 'zalo_done' => $order->zalo_order_id !== ''] + $order->toApi();
    }

    /** Giá và tồn kho bán lẻ. Giá trống là thôi bán lẻ. */
    public function product(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['price' => 'nullable|integer|min:1000|max:1000000000', 'stock' => 'required_with:price|nullable|integer|min:0|max:1000000'],
            [], ['price' => 'giá bán lẻ', 'stock' => 'tồn kho']);
        if (($data['price'] ?? null) === null) {
            DB::table('store_products')->where('product_id', $product->id)->delete();
        } else {
            DB::table('store_products')->updateOrInsert(['product_id' => $product->id], ['price' => $data['price'], 'stock' => $data['stock']]);
        }

        return response()->json(['retail' => DB::table('store_products')->where('product_id', $product->id)->first(['price', 'stock'])]);
    }

    public function settings(): JsonResponse
    {
        $config = Store::config();
        foreach (Store::SECRETS as $key) {
            $config["has_$key"] = $config[$key] !== '';
            unset($config[$key]);
        }

        return response()->json($config + ['banks' => Payment::BANKS, 'notify_url' => url('v1/store/zalo/notify')]);
    }

    public function update(Request $request): JsonResponse
    {
        $names = ['name' => 'tên cửa hàng', 'phone' => 'số điện thoại', 'shipping_fee' => 'phí giao hàng', 'bank_bin' => 'ngân hàng', 'account_no' => 'số tài khoản',
            'account_name' => 'tên chủ tài khoản', 'app_id' => 'Mini App ID', 'app_secret' => 'App Secret', 'private_key' => 'Private Key'];
        $data = $request->validate(['enabled' => 'required|boolean', 'sandbox' => 'required|boolean', 'name' => 'nullable|string|max:100',
            'phone' => ['nullable', 'string', 'regex:/^0\d{8,10}$/'], 'shipping_fee' => 'nullable|integer|min:0|max:10000000',
            'bank_bin' => ['nullable', Rule::in(array_keys(Payment::BANKS))], 'account_no' => ['nullable', 'string', 'regex:/^[0-9]{4,20}$/'],
            'account_name' => 'nullable|string|max:60', 'app_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'app_secret' => 'nullable|string|max:200', 'private_key' => 'nullable|string|max:200'], [], $names);
        // Ô khóa để trống là giữ khóa cũ
        $data = array_filter($data, fn ($v, $k) => $v !== null || ! in_array($k, Store::SECRETS, true), ARRAY_FILTER_USE_BOTH);
        $data['shipping_fee'] = (int) ($data['shipping_fee'] ?? 0);
        $data['account_name'] = strtoupper(Str::ascii((string) ($data['account_name'] ?? '')));
        $data = array_map(fn ($v) => $v ?? '', $data);
        $missing = array_diff_key(array_filter(array_merge(Store::config(), $data), fn ($v) => $v === ''), ['enabled' => 0]);
        if ($data['enabled'] && $missing) {
            throw ApiException::invalid('Muốn mở cửa hàng thì điền thêm: '.implode(', ', array_intersect_key($names, $missing)).'.');
        }
        Store::save($data);

        return $this->settings();
    }
}

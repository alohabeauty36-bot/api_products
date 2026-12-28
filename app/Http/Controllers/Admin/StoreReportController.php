<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Models\StoreOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Doanh thu bán lẻ. Tính theo ngày nhận tiền; đơn đã hoàn tiền không tính. */
class StoreReportController
{
    private const MAX_EXPORT = 10000;

    public function show(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $monthly = $from->diffInDays($to) > 62;
        $format = $monthly ? 'Y-m' : 'Y-m-d';
        $periods = [];
        for ($d = $monthly ? $from->copy()->startOfMonth() : $from->copy(); $d <= $to; $monthly ? $d->addMonth() : $d->addDay()) {
            $periods[$d->format($format)] = ['period' => $d->format($format), 'orders' => 0, 'goods' => 0, 'shipping' => 0, 'total' => 0];
        }
        $products = [];
        $paid = StoreOrder::query()->where('payment', 'paid')->whereBetween('paid_at', [$from, $to])->select(['id', 'paid_at', 'total', 'shipping_fee', 'items']);
        foreach ($paid->lazyById(1000) as $o) {
            $row = &$periods[$o->paid_at->format($format)];
            $row['orders']++;
            $row['goods'] += $o->total - $o->shipping_fee;
            $row['shipping'] += $o->shipping_fee;
            $row['total'] += $o->total;
            unset($row);
            foreach ($o->items as $i) {
                $key = $i['product_id'].'|'.($i['variant_id'] ?? '');       // mỗi phân loại một dòng
                $products[$key] ??= ['id' => $i['product_id'], 'name' => $i['name'], 'quantity' => 0, 'amount' => 0];
                $products[$key]['quantity'] += $i['quantity'];
                $products[$key]['amount'] += $i['quantity'] * $i['price'];
            }
        }
        $sum = fn (string $key) => array_sum(array_column($periods, $key));
        $placed = StoreOrder::query()->whereBetween('created_at', [$from, $to]);
        $debt = StoreOrder::query()->where(['status' => 'done', 'payment' => 'unpaid'])->toBase()->selectRaw('count(*) as n, coalesce(sum(total), 0) as total')->first();

        return response()->json(['from' => $from->toDateString(), 'to' => $to->toDateString(), 'monthly' => $monthly,
            'totals' => ['orders' => $sum('orders'), 'goods' => $sum('goods'), 'shipping' => $sum('shipping'), 'total' => $sum('total'),
                'placed' => $placed->clone()->count(), 'canceled' => $placed->clone()->where('status', 'canceled')->count()],
            'debt' => ['orders' => (int) $debt->n, 'total' => (int) $debt->total],
            'periods' => array_reverse(array_values($periods)),
            'products' => collect($products)->sortByDesc('quantity')->take(20)->values()]);
    }

    /** Đơn đặt trong khoảng ngày, để trang quản trị ghi ra file Excel. */
    public function orders(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $orders = StoreOrder::query()->whereBetween('created_at', [$from, $to]);
        if ($orders->clone()->count() > self::MAX_EXPORT) {
            throw ApiException::invalid('Khoảng ngày này có hơn '.number_format(self::MAX_EXPORT, 0, ',', '.').' đơn. Chọn khoảng ngắn hơn rồi tải từng phần.');
        }

        return response()->json(['items' => $orders->orderBy('id')->get()->map(fn (StoreOrder $o) => $o->toApi() + ['paid_at' => $o->paid_at?->toIso8601String()])]);
    }

    /** @return array{Carbon, Carbon} */
    private function range(Request $request): array
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from'],
            ['to.after_or_equal' => 'Ngày kết thúc phải sau ngày bắt đầu.'], ['from' => 'từ ngày', 'to' => 'đến ngày']);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        if ($from->diffInDays($to) > 1100) {
            throw ApiException::invalid('Xem tối đa 3 năm một lần. Chọn khoảng ngày ngắn hơn.');
        }

        return [$from, $to];
    }
}

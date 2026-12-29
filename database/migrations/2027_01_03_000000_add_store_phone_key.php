<?php

use App\Models\StoreOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tìm đơn bằng số điện thoại: cột phone mã hóa nên không tìm được, cột này lưu dấu vết có khóa của số đó. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->char('phone_key', 32)->nullable()->index());
        $this->fill();
    }

    /** Đơn đã có từ trước. */
    public function fill(): void
    {
        // Khách đã yêu cầu xóa dữ liệu thì không tìm ra bằng số điện thoại nữa
        foreach (StoreOrder::query()->whereNull('erase_at')->select(['id', 'phone'])->lazyById(500) as $order) {
            DB::table('store_orders')->where('id', $order->id)->update(['phone_key' => StoreOrder::phoneKey((string) $order->phone)]);
        }
    }

    public function down(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn('phone_key'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bán lẻ: vận đơn, lý do hủy, ghi chú, lịch sử đơn, giá khuyến mãi, hàng chỉ bán lẻ. Kèm quyền nhân viên và hủy lần gia hạn nhầm. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->boolean('retail_only')->default(false));      // chỉ bán trên Mini App, không gửi cho app Shopee

        Schema::table('store_products', function (Blueprint $t) {
            $t->unsignedBigInteger('sale_price')->nullable();
            $t->dateTime('sale_until')->nullable();             // trống là giảm tới khi bỏ giá khuyến mãi
        });

        Schema::table('store_orders', function (Blueprint $t) {
            $t->string('zone', 60)->default('');                // khu vực giao hàng khách chọn
            $t->string('carrier', 60)->default('');
            $t->string('tracking_code', 60)->default('');
            $t->string('cancel_reason', 200)->default('');      // khách thấy
            $t->text('staff_note')->nullable();                 // mã hóa, khách không thấy
            $t->dateTime('paid_at')->nullable()->index();
            $t->dateTime('done_at')->nullable();
        });
        // Đơn cũ không ghi giờ thu tiền: lấy lần sửa gần nhất
        DB::table('store_orders')->where('payment', 'paid')->update(['paid_at' => DB::raw('updated_at')]);
        DB::table('store_orders')->where('status', 'done')->update(['done_at' => DB::raw('updated_at')]);

        Schema::create('store_order_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('store_orders')->cascadeOnDelete();
            $t->string('by', 100);
            $t->string('text', 300);                            // không ghi tên, số điện thoại, địa chỉ khách
            $t->dateTime('created_at');
        });

        Schema::table('payments', fn (Blueprint $t) => $t->unsignedBigInteger('store_order_id')->nullable()->index());
        Schema::table('renewals', fn (Blueprint $t) => $t->dateTime('reverted_at')->nullable());
        Schema::table('accounts', fn (Blueprint $t) => $t->json('permissions')->nullable());             // trống là toàn quyền; chỉ xét với gói Quản trị
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $t) => $t->dropColumn('permissions'));
        Schema::table('renewals', fn (Blueprint $t) => $t->dropColumn('reverted_at'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('store_order_id'));
        Schema::dropIfExists('store_order_events');
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn(['zone', 'carrier', 'tracking_code', 'cancel_reason', 'staff_note', 'paid_at', 'done_at']));
        Schema::table('store_products', fn (Blueprint $t) => $t->dropColumn(['sale_price', 'sale_until']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('retail_only'));
    }
};

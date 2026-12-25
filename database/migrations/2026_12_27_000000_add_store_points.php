<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tích điểm cho người mua lẻ. Số dư tính từ đơn hàng (StoreOrder::BALANCE) nên không có bảng điểm riêng. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_rewards', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->integer('points');
            $t->integer('discount')->default(0);        // số tiền giảm; 0 là quà tặng kèm đơn
            $t->integer('stock')->nullable();           // trống là không giới hạn
        });

        Schema::table('store_orders', function (Blueprint $t) {
            $t->integer('points')->default(0);          // được cộng khi đơn đã giao và đã thu tiền
            $t->integer('points_used')->default(0);
            $t->json('reward')->nullable();             // chép quà hoặc voucher lúc đặt
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn(['points', 'points_used', 'reward']));
        Schema::dropIfExists('store_rewards');
    }
};

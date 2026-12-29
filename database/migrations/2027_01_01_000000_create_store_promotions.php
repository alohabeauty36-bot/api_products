<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mã giảm giá, quà cảm ơn mua lại, giới thiệu bạn bè của phần bán lẻ. Số lượt dùng, điểm giới thiệu tính từ đơn hàng nên hủy đơn là tự đúng lại. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_coupons', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 100);
            $t->unsignedInteger('discount');
            $t->unsignedInteger('min_goods')->default(0);
            $t->dateTime('ends_at')->nullable();                // trống là chưa định ngày hết hạn
            $t->unsignedInteger('total_limit')->nullable();     // số lượt dùng của mọi khách, trống là không giới hạn
            $t->unsignedInteger('buyer_limit')->default(1);     // số lượt của mỗi khách
            $t->boolean('listed')->default(true);               // hiện cho mọi khách; không thì phải gõ mã
            $t->boolean('active')->default(true);
            $t->string('buyer', 64)->nullable()->index();       // quà cảm ơn, chỉ khách này dùng được
            $t->unsignedBigInteger('order_id')->nullable()->unique();   // đơn được tặng quà cảm ơn
        });

        Schema::create('store_referrals', function (Blueprint $t) {
            $t->string('buyer', 64)->primary();
            $t->string('code', 12)->unique();                   // mã ngẫu nhiên, để không lộ mã Zalo của người giới thiệu
        });

        Schema::table('store_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('coupon_id')->nullable()->index();
            $t->string('referrer', 64)->nullable()->index();    // người giới thiệu khách này
            $t->unsignedInteger('referral_points')->default(0); // mỗi bên được cộng khi đơn đã giao và đã thu tiền
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn(['coupon_id', 'referrer', 'referral_points']));
        Schema::dropIfExists('store_referrals');
        Schema::dropIfExists('store_coupons');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Xóa dữ liệu người mua lẻ khi khách yêu cầu (StoreErasure). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', function (Blueprint $t) {
            $t->dateTime('erase_at')->nullable()->index();      // khách đã yêu cầu xóa; tới lúc này thì xóa nốt người nhận
            $t->dateTime('erased_at')->nullable();              // đã xóa hết thông tin khách, chỉ còn số liệu bán hàng
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn(['erase_at', 'erased_at']));
    }
};

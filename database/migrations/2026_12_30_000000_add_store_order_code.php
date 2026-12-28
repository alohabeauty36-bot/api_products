<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Mã đơn bán lẻ lưu thành cột riêng. Đơn cũ giữ mã khách đã thấy và đã ghi khi chuyển khoản. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->string('code', 20)->nullable()->unique());
        DB::table('store_orders')->update(['code' => DB::raw("concat('DH', id)")]);
    }

    public function down(): void
    {
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn('code'));
    }
};

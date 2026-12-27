<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Banner chạy ở trang chủ Zalo Mini App. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_banners', function (Blueprint $t) {
            $t->id();
            $t->string('image', 500);
            $t->string('alt', 150);
            $t->string('link_type', 10)->default('none');       // product, line, points, none
            $t->string('link_value', 100)->default('');         // mã sản phẩm hoặc tên loại hàng
            $t->integer('position')->default(1);
            $t->boolean('active')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_banners');
    }
};

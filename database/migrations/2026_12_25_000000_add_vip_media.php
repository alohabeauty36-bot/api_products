<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ảnh, video kho VIP: đọc từ thư mục riêng tư bằng tài khoản dịch vụ Google, khách tải qua máy chủ. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_media', function (Blueprint $t) {
            $t->boolean('vip')->default(false)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('product_media', function (Blueprint $t) {
            $t->dropColumn('vip');
        });
    }
};

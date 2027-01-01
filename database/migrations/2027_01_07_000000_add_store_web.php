<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bán lẻ trên website: đơn ghi nguồn zalo hay web, và tài khoản khách đăng nhập web bằng Google. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_orders', function (Blueprint $t) {
            $t->string('source', 10)->default('zalo')->index();     // zalo | web. Đơn có trước cột này đều từ Zalo Mini App
        });
        Schema::create('store_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('google_key', 32)->unique();                 // băm có khóa của mã tài khoản Google, không lưu mã gốc và email
            $t->string('buyer', 64)->unique();                      // web-..., hoặc mã Zalo sau khi khách nối hai tài khoản
            $t->text('name');                                       // mã hóa bằng Vault
            $t->string('session', 32);                              // đổi là mọi phiên đăng nhập của tài khoản này hết hiệu lực
            $t->dateTimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_accounts');
        Schema::table('store_orders', fn (Blueprint $t) => $t->dropColumn('source'));
    }
};

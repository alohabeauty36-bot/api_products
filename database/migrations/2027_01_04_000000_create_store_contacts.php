<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Những lần cửa hàng soạn tin cảm ơn, tặng voucher cho khách cũ, để không nhắn trùng. Không lưu tên, số điện thoại hay nội dung tin. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('buyer', 64)->index();
            $t->string('kind', 10);                             // thanks: cảm ơn, voucher: tặng mã, stop: khách không muốn nhận tin
            $t->unsignedBigInteger('coupon_id')->nullable();
            $t->string('by', 100);
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_contacts');
    }
};

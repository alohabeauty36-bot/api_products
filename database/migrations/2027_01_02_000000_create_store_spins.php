<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lượt quay trúng mã giảm giá: mỗi đơn đã giao một lượt. Không ghi ai quay, chỉ để không quay lại và cộng mức chi trong tháng. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_spins', function (Blueprint $t) {
            $t->unsignedBigInteger('order_id')->primary();
            $t->unsignedInteger('discount');
            $t->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_spins');
    }
};

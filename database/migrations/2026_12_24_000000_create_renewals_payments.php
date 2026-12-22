<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tiền chuyển khoản báo về qua SePay. Mỗi giao dịch một dòng, kể cả khoản không khớp khách nào
        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 20);                                 // sepay
            $t->string('provider_ref', 100);                            // mã giao dịch bên SePay, gửi lại không bị cộng hai lần
            $t->unsignedBigInteger('amount');
            $t->string('content', 500)->default('');
            $t->string('bank_ref', 100)->default('');
            $t->unsignedBigInteger('account_id')->nullable()->index();   // khách khớp theo nội dung chuyển khoản
            $t->string('status', 12);                                   // applied | unmatched | ignored
            $t->string('note', 300)->default('');
            $t->dateTime('paid_at');
            $t->dateTime('created_at');
            $t->unique(['provider', 'provider_ref']);
            $t->index(['status', 'id']);
        });

        // Mỗi lần gia hạn: tay ở trang quản trị hay tự động khi tiền về. Xóa khách vẫn giữ để tính doanh thu
        Schema::create('renewals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $t->string('username', 100);
            $t->string('plan', 20);
            $t->unsignedSmallInteger('months');
            $t->unsignedBigInteger('amount')->default(0);              // đồng
            $t->string('source', 10);                                   // admin | bank
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->string('note', 300)->default('');
            $t->string('by', 100)->default('');                         // người quản trị bấm gia hạn
            $t->dateTime('expires_before')->nullable();
            $t->dateTime('expires_after');
            $t->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewals');
        Schema::dropIfExists('payments');
    }
};

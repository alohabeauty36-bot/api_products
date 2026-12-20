<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Không khóa ngoại tới accounts: xóa tài khoản thì nhật ký cũ vẫn còn tên để tra
        Schema::create('api_logs', function (Blueprint $t) {
            $t->id();
            $t->dateTime('created_at')->index();
            $t->string('source', 10);                           // app | admin | client (app báo lại, không tới được máy chủ)
            $t->unsignedBigInteger('account_id')->nullable();
            $t->string('username', 100)->default('');
            $t->string('device', 10)->default('');              // mã máy rút gọn 5F0C-9A3B
            $t->string('app_version', 20)->default('');
            $t->string('method', 10);
            $t->string('route', 100)->default('');              // v1/products/{id}/media, trống = địa chỉ không có
            $t->string('path', 200);
            $t->unsignedSmallInteger('status');                 // 0 = không có trả lời
            $t->string('code', 40)->default('');
            $t->string('message', 500)->default('');
            $t->unsignedInteger('ms')->default(0);
            $t->string('ip', 45)->default('');
            $t->index(['account_id', 'id']);
            $t->index(['status', 'id']);
        });

        Schema::create('server_errors', function (Blueprint $t) {
            $t->id();
            $t->char('fingerprint', 40)->unique();              // cùng lỗi, cùng chỗ thì gộp một dòng
            $t->string('kind', 150);
            $t->text('message');
            $t->string('place', 250);
            $t->text('trace');
            $t->string('path', 200)->default('');
            $t->string('username', 100)->default('');
            $t->unsignedInteger('count')->default(1);
            $t->dateTime('first_at');
            $t->dateTime('last_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_errors');
        Schema::dropIfExists('api_logs');
    }
};

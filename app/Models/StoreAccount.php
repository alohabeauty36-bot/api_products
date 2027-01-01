<?php

namespace App\Models;

use App\Casts\Sealed;
use Illuminate\Database\Eloquent\Model;

/** Khách đăng nhập website bằng Google. Đơn, điểm, đánh giá gắn với buyer, không gắn với bảng này. */
class StoreAccount extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['name' => Sealed::class];
}

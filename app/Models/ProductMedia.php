<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductMedia extends Model
{
    public const KINDS = ['covers' => 'cover', 'images' => 'image', 'videos' => 'video'];

    public $timestamps = false;

    protected $table = 'product_media';

    protected $guarded = ['id'];

    protected $casts = ['vip' => 'boolean'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

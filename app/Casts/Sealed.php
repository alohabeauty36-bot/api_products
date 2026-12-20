<?php

namespace App\Casts;

use App\Services\Vault;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** Cột lưu dạng mã hóa. Không tìm bằng SQL trên cột này được. */
class Sealed implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Vault::open($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Vault::seal((string) $value);
    }
}

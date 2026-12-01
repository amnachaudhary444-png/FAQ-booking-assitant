<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessPolicy extends Model
{
    protected $fillable = ['key', 'value'];

    /** All policies as [key => value]. */
    public static function map(): array
    {
        return static::query()->orderBy('key')->pluck('value', 'key')->all();
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::query()->where('key', $key)->value('value') ?? $default;
    }
}

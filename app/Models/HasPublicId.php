<?php

namespace App\Models;

use Illuminate\Support\Str;

/** Identificativo pubblico non indovinabile, da usare negli URL al posto dell'id numerico. */
trait HasPublicId
{
    protected static function bootHasPublicId(): void
    {
        static::creating(fn ($model) => $model->public_id ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}

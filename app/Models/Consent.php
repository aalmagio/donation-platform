<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un consenso dato o negato. Non si modifica: se cambia se ne registra uno nuovo. */
class Consent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['granted' => 'boolean'];
    }
}

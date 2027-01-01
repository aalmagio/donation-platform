<?php

namespace App\Models;

use App\Enums\CrmSyncStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stato dell'invio di una donazione a un CRM. */
class CrmSync extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'status' => CrmSyncStatus::class,
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Donation, $this> */
    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }
}

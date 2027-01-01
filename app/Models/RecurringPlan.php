<?php

namespace App\Models;

use App\Enums\Frequency;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecurringPlan extends Model
{
    use HasPublicId;

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'frequency' => Frequency::class,
            'status' => PlanStatus::class,
            'method' => PaymentMethod::class,
            'token' => 'encrypted',
            'token_expires_at' => 'date',
            'started_on' => 'date',
            'next_charge_on' => 'date',
        ];
    }

    /** @return HasMany<Donation, $this> */
    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    /** Il pagamento fatto dal donatore, a cui si agganciano gli addebiti successivi. */
    public function firstPayment(): Payment
    {
        return Payment::query()
            ->whereIn('donation_id', $this->donations()->where('installment', 0)->select('id'))
            ->where('status', PaymentStatus::Paid)
            ->firstOrFail();
    }

    /**
     * Data della rata numero $n, contando da 0 per la prima.
     * Parte sempre dall'inizio, così chi dona dal 31 gennaio torna al 31 dopo febbraio.
     */
    public function chargeDate(int $n): CarbonInterface
    {
        $months = $this->frequency === Frequency::Year ? 12 * $n : $n;

        return $this->started_on->copy()->addMonthsNoOverflow($months);
    }
}

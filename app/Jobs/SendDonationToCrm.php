<?php

namespace App\Jobs;

use App\Enums\CrmSyncStatus;
use App\Models\CrmSync;
use App\Services\Integrations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/** Invia una donazione al CRM. Se fallisce riprova, a intervalli sempre più lunghi. */
class SendDonationToCrm implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public function __construct(public CrmSync $sync) {}

    /** @return list<int> attese in secondi: da un minuto a dodici ore */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800, 21600, 43200];
    }

    public function handle(Integrations $integrations): void
    {
        if ($this->sync->status === CrmSyncStatus::Synced) {
            return;
        }

        $this->sync->increment('attempts');

        try {
            $result = $integrations->crm($this->sync->crm)->push($this->sync->donation);
        } catch (Throwable $e) {
            $this->sync->update(['last_error' => Str::limit($e->getMessage(), 500)]);

            throw $e;
        }

        $this->sync->update([
            'status' => CrmSyncStatus::Synced,
            'external_donor_id' => $result->donorId,
            'external_donation_id' => $result->donationId,
            'last_error' => null,
            'synced_at' => now(),
        ]);
    }

    public function failed(?Throwable $e): void
    {
        $this->sync->update(['status' => CrmSyncStatus::Failed]);
    }
}

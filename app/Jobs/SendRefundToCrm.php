<?php

namespace App\Jobs;

use App\Contracts\RecordsRefunds;
use App\Enums\CrmSyncStatus;
use App\Models\Refund;
use App\Services\Integrations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Registra nel CRM un rimborso eseguito. Aspetta che ci sia arrivata la donazione. */
class SendRefundToCrm implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public function __construct(public Refund $refund, public string $crm) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800, 21600, 43200];
    }

    public function handle(Integrations $integrations): void
    {
        $connector = $integrations->crm($this->crm);

        if (! $connector instanceof RecordsRefunds) {
            $this->refund->update(['crm_status' => null]);

            return;
        }

        try {
            // Un rimborso alla volta per pagamento: il connettore confronta i totali.
            Cache::lock("crm-refund-{$this->refund->payment_id}", 300)->block(30, function () use ($connector) {
                if ($this->refund->refresh()->crm_status === CrmSyncStatus::Synced) {
                    return;
                }

                $donation = $this->refund->payment->donation->crmSyncs()
                    ->where('crm', $this->crm)->where('status', CrmSyncStatus::Synced)->first()
                    ?? throw new RuntimeException('La donazione non è ancora nel CRM.');

                $connector->pushRefund($this->refund, $donation);
                $this->refund->update(['crm_status' => CrmSyncStatus::Synced, 'crm_error' => null]);
            });
        } catch (Throwable $e) {
            $this->refund->update(['crm_error' => Str::limit($e->getMessage(), 250, '')]);

            throw $e;
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->refund->update(['crm_status' => CrmSyncStatus::Failed]);
    }
}

<?php

namespace App\Services;

use App\Contracts\SupportsRefunds;
use App\Enums\CrmSyncStatus;
use App\Enums\DonationStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Exceptions\GatewayException;
use App\Jobs\SendRefundToCrm;
use App\Models\Donation;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** Rimborsa una donazione pagata, per intero o in parte. */
class RefundDonation
{
    public function __construct(private Integrations $integrations) {}

    /** @param int|null $amount in centesimi; null = tutto ciò che resta */
    public function __invoke(Donation $donation, ?int $amount = null, ?string $reason = null): Refund
    {
        $refund = DB::transaction(function () use ($donation, $amount, $reason) {
            // Il blocco impedisce a due richieste contemporanee di superare insieme l'importo.
            $payment = $donation->payments()->where('status', PaymentStatus::Paid)->lockForUpdate()->first()
                ?? throw new InvalidArgumentException('La donazione non risulta pagata.');

            if (! $this->integrations->gateway($payment->gateway) instanceof SupportsRefunds) {
                throw new InvalidArgumentException("Il gateway [$payment->gateway] non rimborsa da qui: usa la sua dashboard.");
            }

            $left = $payment->refundable();
            $amount ??= $left;

            if ($amount < 1 || $amount > $left) {
                throw new InvalidArgumentException('Importo non valido: si possono rimborsare al massimo '.number_format($left / 100, 2, ',', '').' '.$payment->currency.'.');
            }

            return $payment->refunds()->create(['amount' => $amount, 'status' => RefundStatus::Pending, 'reason' => $reason]);
        });

        return $this->process($refund);
    }

    /** Chiede l'esito al gateway. Si può ripetere finché il rimborso è in sospeso. */
    public function process(Refund $refund): Refund
    {
        if ($refund->status !== RefundStatus::Pending) {
            return $refund;
        }

        $error = null;

        try {
            $status = $this->integrations->gateway($refund->payment->gateway)->refund($refund);
        } catch (Throwable $e) {
            report($e);
            $error = Str::limit($e->getMessage(), 250, '');
            // Senza un rifiuto esplicito i soldi potrebbero essere partiti: resta in sospeso.
            $status = $e instanceof GatewayException && $e->rejected ? RefundStatus::Failed : RefundStatus::Pending;
        }

        return DB::transaction(function () use ($refund, $status, $error) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);

            $refund->update([
                'status' => $status,
                'error' => $error,
                'refunded_at' => $status === RefundStatus::Completed ? now() : null,
            ]);

            // Nel CRM va solo se ci va anche la donazione.
            if ($status === RefundStatus::Completed && ($sync = $payment->donation->crmSyncs()->first())) {
                $refund->update(['crm_status' => CrmSyncStatus::Pending]);
                SendRefundToCrm::dispatch($refund, $sync->crm)->afterCommit();
            }

            $completed = (int) $payment->refunds()->where('status', RefundStatus::Completed)->sum('amount');

            if ($completed >= $payment->amount) {
                $payment->donation->update(['status' => DonationStatus::Refunded]);
            }

            return $refund;
        });
    }
}

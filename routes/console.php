<?php

use App\Enums\CrmSyncStatus;
use App\Enums\PlanStatus;
use App\Enums\RefundStatus;
use App\Gateways\SatispayClient;
use App\Jobs\SendDonationToCrm;
use App\Jobs\SendRefundToCrm;
use App\Models\CrmSync;
use App\Models\Donation;
use App\Models\Refund;
use App\Services\ChargeInstallments;
use App\Services\ReconcilePayments;
use App\Services\RefundDonation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('donations:charge', function (ChargeInstallments $charge) {
    $totals = $charge();
    $this->info("Rate riuscite: {$totals['paid']}, non riuscite: {$totals['failed']}, in sospeso: {$totals['pending']}");
})->purpose('Addebita le rate delle donazioni regolari');

Artisan::command('donations:reconcile', function (ReconcilePayments $reconcile) {
    $this->info('Pagamenti chiusi: '.$reconcile());
})->purpose('Controlla presso i gateway i pagamenti rimasti in sospeso');

Artisan::command('donations:refund {donation : Identificativo pubblico della donazione} {amount? : Centesimi, se il rimborso è parziale} {--reason=}', function (RefundDonation $refund) {
    $donation = Donation::query()->where('public_id', $this->argument('donation'))->first();
    $amount = $this->argument('amount');

    if ($donation === null || ($amount !== null && ! ctype_digit($amount))) {
        $this->error($donation === null ? 'Donazione non trovata.' : 'L\'importo va indicato in centesimi interi.');

        return 1;
    }

    try {
        $result = $refund($donation, $amount === null ? null : (int) $amount, $this->option('reason'));
    } catch (InvalidArgumentException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $this->line(match ($result->status) {
        RefundStatus::Completed => 'Rimborso eseguito: ',
        RefundStatus::Pending => 'Esito non ancora certo, lo ricontrolla donations:reconcile. Non ripetere il comando: ',
        RefundStatus::Failed => "Rimborso rifiutato ($result->error): ",
    }.number_format($result->amount / 100, 2, ',', '').' '.$result->payment->currency);

    if ($donation->recurringPlan?->status === PlanStatus::Active) {
        $this->warn('La donazione regolare resta attiva: le prossime rate verranno addebitate.');
    }

    return $result->status === RefundStatus::Failed ? 1 : 0;
})->purpose('Rimborsa una donazione, per intero o in parte');

Artisan::command('donations:crm-retry', function () {
    $failed = CrmSync::query()->where('status', CrmSyncStatus::Failed)->lazyById(100);
    $count = 0;

    foreach ($failed as $sync) {
        $this->line("Donazione {$sync->donation->public_id}: $sync->last_error");
        $sync->update(['status' => CrmSyncStatus::Pending]);
        SendDonationToCrm::dispatch($sync);
        $count++;
    }

    foreach (Refund::query()->where('crm_status', CrmSyncStatus::Failed)->lazyById(100) as $refund) {
        $donation = $refund->payment->donation;
        $this->line("Rimborso della donazione $donation->public_id: $refund->crm_error");
        $refund->update(['crm_status' => CrmSyncStatus::Pending]);
        SendRefundToCrm::dispatch($refund, $donation->crmSyncs()->firstOrFail()->crm);
        $count++;
    }

    $this->info("Invii rimessi in coda: $count");
})->purpose('Ripete gli invii al CRM che hanno esaurito i tentativi');

Artisan::command('satispay:activate {--force : Sostituisce le credenziali esistenti}', function (SatispayClient $satispay) {
    if ($satispay->isActivated() && ! $this->option('force')) {
        $this->error('Satispay è già attivato. Per sostituire le credenziali usa --force.');

        return 1;
    }

    // Chiesto a schermo, così il codice non resta nella cronologia della shell.
    $satispay->activate(trim((string) $this->secret('Codice di attivazione, dalla dashboard di Satispay')));
    $this->info('Satispay è attivato.');
})->purpose('Collega il negozio Satispay con un codice di attivazione');

Schedule::command('donations:reconcile')->hourly()->withoutOverlapping(120);
Schedule::command('donations:charge')->hourlyAt(30)->withoutOverlapping(120);

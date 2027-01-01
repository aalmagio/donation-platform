<?php

use App\Gateways\SatispayClient;
use App\Services\ChargeInstallments;
use App\Services\ReconcilePayments;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('donations:charge', function (ChargeInstallments $charge) {
    $totals = $charge();
    $this->info("Rate riuscite: {$totals['paid']}, non riuscite: {$totals['failed']}, in sospeso: {$totals['pending']}");
})->purpose('Addebita le rate delle donazioni regolari');

Artisan::command('donations:reconcile', function (ReconcilePayments $reconcile) {
    $this->info('Pagamenti chiusi: '.$reconcile());
})->purpose('Controlla presso i gateway i pagamenti rimasti in sospeso');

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

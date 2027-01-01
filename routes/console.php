<?php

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

Schedule::command('donations:reconcile')->hourly()->withoutOverlapping(120);
Schedule::command('donations:charge')->hourlyAt(30)->withoutOverlapping(120);

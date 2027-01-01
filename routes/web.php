<?php

use App\Http\Controllers\DonationPageController;
use App\Http\Controllers\DonationReturnController;
use App\Http\Controllers\FakeGatewayController;
use Illuminate\Support\Facades\Route;

Route::get('dona/{campaign}', DonationPageController::class)->name('donate');

Route::get('donations/{donation}/return', DonationReturnController::class)
    ->whereUuid('donation')
    ->name('donations.return');

if (! app()->isProduction()) {
    Route::get('fake-gateway/{reference}', [FakeGatewayController::class, 'show'])->name('fake-gateway.show');
    Route::post('fake-gateway/{reference}', [FakeGatewayController::class, 'update'])->name('fake-gateway.update');
}

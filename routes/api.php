<?php

use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\DonationController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

// La documentazione di queste rotte è in docs/openapi.yaml.
Route::prefix('v1')->group(function () {
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
    Route::post('campaigns/{campaign}/donations', [DonationController::class, 'store'])
        ->middleware('throttle:donations')
        ->name('donations.store');
    Route::get('donations/{donation}', [DonationController::class, 'show'])->whereUuid('donation')->name('donations.show');

    // Alcuni gateway notificano in GET.
    Route::match(['get', 'post'], 'webhooks/{gateway}', WebhookController::class)->name('webhooks.handle');
});

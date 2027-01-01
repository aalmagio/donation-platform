<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Frena chi usa il modulo per provare carte rubate.
        RateLimiter::for('donations', fn (Request $request) => Limit::perMinute(config('donations.rate_limit'))->by($request->ip()));
    }
}

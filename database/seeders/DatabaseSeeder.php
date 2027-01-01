<?php

namespace Database\Seeders;

use App\Models\Campaign;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Crea la campagna "demo" per provare il sistema in locale. */
    public function run(): void
    {
        if (! Campaign::query()->where('slug', 'demo')->exists()) {
            Campaign::factory()->create(['slug' => 'demo', 'name' => 'Campagna dimostrativa', 'allowed_origins' => []]);
        }
    }
}

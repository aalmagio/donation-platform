<?php

namespace Database\Factories;

use App\Models\Campaign;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Campaign> */
class CampaignFactory extends Factory
{
    public function definition(): array
    {
        return [
            'slug' => fake()->unique()->slug(3),
            'name' => fake()->sentence(3),
            'active' => true,
            'amounts' => [
                'once' => ['min' => 500, 'suggested' => [2000, 3000, 5000, 10000]],
                'month' => ['min' => 500, 'suggested' => [1000, 1500, 2500, 5000]],
                'year' => ['min' => 5000, 'suggested' => [12000, 18000, 30000, 60000]],
            ],
            'allowed_origins' => ['https://landing.example.org'],
        ];
    }
}

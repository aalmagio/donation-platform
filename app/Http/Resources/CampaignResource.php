<?php

namespace App\Http\Resources;

use App\Models\Campaign;
use App\Services\Integrations;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Campaign */
class CampaignResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $methods = app(Integrations::class)->availableMethods();

        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'currency' => config('donations.currency'),
            'amounts' => $this->amounts,
            'methods' => array_map(
                fn (string $method, bool $recurring) => ['method' => $method, 'recurring' => $recurring],
                array_keys($methods),
                $methods,
            ),
            'consents' => array_map(
                fn (string $purpose, bool $required) => ['purpose' => $purpose, 'required' => $required],
                array_keys(config('donations.consents')),
                config('donations.consents'),
            ),
        ];
    }
}

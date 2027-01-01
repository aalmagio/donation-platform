<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CampaignResource;
use App\Models\Campaign;

class CampaignController extends Controller
{
    public function show(Campaign $campaign): CampaignResource
    {
        abort_unless($campaign->active, 404);

        return new CampaignResource($campaign);
    }
}

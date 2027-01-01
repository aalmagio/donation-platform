<?php

namespace App\Crm;

use App\Contracts\CrmConnector;
use App\Data\CrmResult;
use App\Models\Donation;

/** CRM finto per sviluppo e test: risponde sempre di sì e non invia nulla. */
class FakeCrm implements CrmConnector
{
    public function push(Donation $donation): CrmResult
    {
        return new CrmResult("donor-{$donation->donor->public_id}", "donation-{$donation->public_id}");
    }
}

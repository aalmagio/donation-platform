<?php

namespace App\Crm;

use App\Contracts\CrmConnector;
use App\Contracts\RecordsRefunds;
use App\Data\CrmResult;
use App\Models\CrmSync;
use App\Models\Donation;
use App\Models\Refund;

/** CRM finto per sviluppo e test: risponde sempre di sì e non invia nulla. */
class FakeCrm implements CrmConnector, RecordsRefunds
{
    public function push(Donation $donation): CrmResult
    {
        return new CrmResult("donor-{$donation->donor->public_id}", "donation-{$donation->public_id}");
    }

    public function pushRefund(Refund $refund, CrmSync $donation): void {}
}

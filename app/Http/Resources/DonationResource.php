<?php

namespace App\Http\Resources;

use App\Enums\Frequency;
use App\Enums\PaymentStatus;
use App\Models\Donation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Chi conosce l'id può leggere questa risposta: niente dati personali.
 *
 * @mixin Donation
 */
class DonationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $payment = $this->latestPayment;

        return [
            'id' => $this->public_id,
            'status' => $this->status,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'frequency' => $this->recurringPlan->frequency ?? Frequency::Once,
            'payment' => [
                'method' => $payment->method,
                'status' => $payment->status,
                'redirect_url' => $payment->status === PaymentStatus::Pending ? $payment->redirect_url : null,
            ],
        ];
    }
}

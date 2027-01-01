<?php

namespace App\Enums;

enum DonationStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    /** Rimborsata per intero. Con un rimborso parziale resta pagata. */
    case Refunded = 'refunded';
}

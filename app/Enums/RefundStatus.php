<?php

namespace App\Enums;

enum RefundStatus: string
{
    /** Chiesto, esito non ancora certo. */
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}

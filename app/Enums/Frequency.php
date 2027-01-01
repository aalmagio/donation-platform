<?php

namespace App\Enums;

enum Frequency: string
{
    case Once = 'once';
    case Month = 'month';
    case Year = 'year';

    public function isRecurring(): bool
    {
        return $this !== self::Once;
    }
}

<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Card = 'card';
    case PayPal = 'paypal';
    case Satispay = 'satispay';
}

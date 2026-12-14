<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentMethod: string
{
    case Mpesa = 'mpesa';
    case Bank = 'bank';
    case Cash = 'cash';
}
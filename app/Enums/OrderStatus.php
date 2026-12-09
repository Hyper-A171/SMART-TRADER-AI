<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'PENDING';
    case Open = 'OPEN';
    case Filled = 'FILLED';
    case Cancelled = 'CANCELLED';
    case Rejected = 'REJECTED';
}

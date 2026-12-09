<?php

namespace App\Enums;

enum OrderType: string
{
    case Market = 'MARKET';
    case Limit = 'LIMIT';
    case StopLoss = 'STOP_LOSS';
    case Target = 'TARGET';
}

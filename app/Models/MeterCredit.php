<?php

namespace App\Models;

use App\Services\MeterCreditService;

/** One movement on a prepaid meter's credit: a top-up, use, adjustment or refund. See {@see MeterCreditService}. */
class MeterCredit extends PmsModel
{
    protected $table = 'meter_credits';

    protected $casts = [
        'amount' => 'integer',
        'balanceAfter' => 'integer',
        'units' => 'float',
        'rate' => 'float',
        'fromReading' => 'float',
        'reading' => 'float',
    ];
}

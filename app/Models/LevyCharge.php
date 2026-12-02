<?php

namespace App\Models;

use App\Services\LevyBillingService;

/** A recurring charge an estate raises on its units. See the migration and {@see LevyBillingService}. */
class LevyCharge extends PmsModel
{
    protected $table = 'levy_charges';

    protected $casts = [
        'amount' => 'integer',
        'typeRates' => 'array',
        'active' => 'boolean',
        'replacesServiceCharge' => 'boolean',
    ];
}

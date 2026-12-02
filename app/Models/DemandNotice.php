<?php

namespace App\Models;

use App\Services\LevyArrearsService;

/** A formal demand for a unit's overdue levies, sent to the person who pays them. See {@see LevyArrearsService}. */
class DemandNotice extends PmsModel
{
    protected $table = 'demand_notices';

    protected $casts = [
        'amount' => 'integer',
        'invoiceIds' => 'array',
    ];
}

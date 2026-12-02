<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\LevyCharge;

/** What an invoice is for, in a word or two, so a reminder about it can say so ("rent", "service charge") instead of calling everything rent. */
class InvoiceLabel
{
    public static function for(Invoice $invoice): string
    {
        if ($invoice->kind !== 'levy') {
            return 'rent';
        }

        $name = $invoice->chargeId ? LevyCharge::query()->whereKey($invoice->chargeId)->value('name') : null;

        return mb_strtolower(trim((string) $name)) ?: 'service charge';
    }
}

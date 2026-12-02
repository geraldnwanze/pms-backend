<?php

namespace App\Models;

/** One charge in a customer's billing history: a checkout, a renewal, an upgrade or a card check. */
class BillingCharge extends PmsModel
{
    protected $table = 'billing_charges';

    protected $casts = ['amount' => 'integer', 'attempt' => 'integer'];
}

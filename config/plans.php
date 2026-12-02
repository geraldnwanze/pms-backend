<?php

/*
|--------------------------------------------------------------------------
| Plans
|--------------------------------------------------------------------------
|
| What a customer can buy. A plan caps the number of units an organization may hold and says which modules it includes
| (`'*'` is all of them). Prices are per month in naira; `null` means "talk to us". The numbers below are placeholders:
| change them here, nothing else needs to move.
|
| A new organization starts on a free trial of `trial.plan`. When the trial ends without a subscription the organization
| can keep working with what it has but cannot add units until it subscribes.
|
*/

return [
    'currency' => 'NGN',

    'trial' => [
        'days' => 14,
        'plan' => 'growth',
    ],

    /*
    | Subscriptions are monthly and paid by card: the customer pays the first month at Paystack's hosted checkout, which saves a
    | token for their card, and a daily job charges that card each month. A failed charge is retried (days after the due date), the
    | account is restricted (no new units) after `restrict_after_days`, and suspended after `suspend_after_days` until it pays.
    */
    'billing' => [
        'retry_days' => [1, 3, 5],
        'restrict_after_days' => 7,
        'suspend_after_days' => 14,
        'card_check_amount' => 50,          // naira, charged to confirm a replacement card and refunded straight away
        'callback_path' => '/billing/callback',
    ],

    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'units' => 10,
            'price' => 10_000,
            'modules' => ['utilities', 'reminders', 'maintenance', 'expenses', 'documents', 'communications', 'planner', 'inspections'],
        ],
        'growth' => [
            'name' => 'Growth',
            'units' => 50,
            'price' => 30_000,
            'modules' => '*',
        ],
        'scale' => [
            'name' => 'Scale',
            'units' => 200,
            'price' => 80_000,
            'modules' => '*',
        ],
        'enterprise' => [
            'name' => 'Enterprise',
            'units' => null,        // no cap
            'price' => null,        // by arrangement: set with `php artisan pms:set-plan`
            'modules' => '*',
        ],
    ],
];

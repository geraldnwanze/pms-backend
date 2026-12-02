<?php

namespace App\Models;

/** A customer's monthly subscription, with the saved card token (encrypted, never serialised). */
class Subscription extends PmsModel
{
    protected $table = 'subscriptions';

    protected $hidden = ['authorizationCode'];

    protected $casts = [
        'authorizationCode' => 'encrypted',
        'cancelAtPeriodEnd' => 'boolean',
        'failedAttempts' => 'integer',
    ];

    public function cardLabel(): string
    {
        return trim(ucfirst((string) ($this->cardBrand ?: 'Card')).' •••• '.($this->last4 ?: '????'));
    }
}

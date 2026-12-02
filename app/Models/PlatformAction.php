<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One thing a platform operator did to a customer. The operators' own log: deliberately not tied to an organization (so it is not part of
 * any customer's data and never leaks into one), and only the platform console reads it.
 */
class PlatformAction extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];
}

<?php

namespace App\Models;

use Illuminate\Support\Carbon;

class Meter extends PmsModel
{
    protected $table = 'meters';

    protected $casts = [
        'history' => 'array',
        'previousReading' => 'float',
        'currentReading' => 'float',
        'billedReading' => 'float',
        'ratePerUnit' => 'float',
        'prepaid' => 'boolean',
        'creditBalance' => 'integer',
    ];

    /** A prepaid meter is "low" when what is left is expected to last fewer than this many days at the recent rate of use. */
    public const LOW_CREDIT_DAYS = 3;

    /** How far back the recent rate of use looks. */
    public const USE_WINDOW_DAYS = 30;

    protected $appends = ['unbilledUnits', 'unbilledAmount', 'remainingUnits', 'dailyUse', 'daysLeft', 'creditState', 'creditAsOf'];

    /** The reading the tenant has been billed up to (a meter never billed starts from its previous reading). */
    public function billedUpTo(): ?float
    {
        return $this->billedReading ?? $this->previousReading ?? $this->currentReading;
    }

    /** Units read but not yet invoiced (never negative; a reading that went backwards is for a person to look at). */
    public function getUnbilledUnitsAttribute(): float
    {
        if ($this->currentReading === null) {
            return 0.0;
        }

        return round(max(0, $this->currentReading - (float) $this->billedUpTo()), 3);
    }

    public function getUnbilledAmountAttribute(): int
    {
        return (int) round($this->unbilledUnits * (float) $this->ratePerUnit);
    }

    // ---- Prepaid credit -----------------------------------------------------------------------------------------------

    /** Units the credit still buys at the meter's rate (none once it is spent), or null when this is not a prepaid meter or has no rate. */
    public function getRemainingUnitsAttribute(): ?float
    {
        if (! $this->prepaid || (float) $this->ratePerUnit <= 0) {
            return null;
        }

        return round(max(0, (int) $this->creditBalance) / (float) $this->ratePerUnit, 2);
    }

    /** Units used per day, from the readings of the last USE_WINDOW_DAYS days; null until there are two readings on different days. */
    public function getDailyUseAttribute(): ?float
    {
        if (! $this->prepaid) {
            return null;
        }

        $history = collect($this->history ?? [])->filter(fn ($h) => isset($h['date'], $h['value']))->sortBy('date')->values();
        if ($history->count() < 2) {
            return null;
        }

        $last = $history->last();
        $since = Carbon::parse($last['date'])->subDays(self::USE_WINDOW_DAYS)->toDateString();
        $window = $history->filter(fn ($h) => $h['date'] >= $since)->values();
        $first = $window->first();

        $days = Carbon::parse($first['date'])->diffInDays(Carbon::parse($last['date']), true);
        $used = (float) $last['value'] - (float) $first['value'];

        return $days >= 1 && $used > 0 ? round($used / $days, 3) : null;
    }

    /** About how many days the credit lasts at the recent rate of use (0 once it is spent); null when that cannot be told. */
    public function getDaysLeftAttribute(): ?int
    {
        if (! $this->prepaid) {
            return null;
        }
        if ((int) $this->creditBalance <= 0) {
            return 0;
        }

        $remaining = $this->remainingUnits;
        $daily = $this->dailyUse;

        return $remaining !== null && $daily ? (int) floor($remaining / $daily) : null;
    }

    /** `out` when the credit is spent, `low` when it is expected to run out within LOW_CREDIT_DAYS, otherwise `ok`; null for a postpaid meter. */
    public function getCreditStateAttribute(): ?string
    {
        if (! $this->prepaid) {
            return null;
        }
        if ((int) $this->creditBalance <= 0) {
            return 'out';
        }

        return $this->daysLeft !== null && $this->daysLeft < self::LOW_CREDIT_DAYS ? 'low' : 'ok';
    }

    /** The date of the latest reading: what "remaining" is as of. */
    public function getCreditAsOfAttribute(): ?string
    {
        if (! $this->prepaid) {
            return null;
        }

        return collect($this->history ?? [])->pluck('date')->filter()->max();
    }
}

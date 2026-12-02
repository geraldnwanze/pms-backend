<?php

namespace App\Models;

use App\Support\Plans;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One customer account. Deliberately not scoped to an organization itself: it is what scoping is done by.
 */
class Organization extends Model
{
    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    /** The Paystack secret is encrypted at rest and never part of any output. */
    protected $hidden = ['paystackSecretKey'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'modules' => 'array', 'paystackSecretKey' => 'encrypted'];
    }

    /** Whether this customer has connected a Paystack account to collect rent into. */
    public function hasPaystack(): bool
    {
        return filled($this->paystackSecretKey);
    }

    /** True when the customer's keys are the platform's own (set up before customers had keys of their own). */
    public function usesPlatformPaystackKeys(): bool
    {
        $platform = (string) config('services.paystack.secret_key');

        return $platform !== '' && $this->hasPaystack() && hash_equals($platform, (string) $this->paystackSecretKey);
    }

    public const TRIALING = 'trialing';

    public const SUBSCRIBED = 'subscribed';

    public const EXPIRED = 'expired';

    /** The paid period has run out but the account is still inside the grace window: full access, and the card is being retried. */
    public const PAST_DUE = 'past_due';

    /** Overdue past the grace window: the account can still be used but cannot add units until it pays. */
    public const LAPSED = 'lapsed';

    public const SUSPENDED_FOR_NON_PAYMENT = 'non-payment';

    public const SUSPENDED_BY_OPERATOR = 'operator';

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /**
     * Where the organization stands commercially: paying (or activated by hand), on a running trial, or neither (a
     * trial that has ended, or no plan at all).
     */
    public function planState(): string
    {
        if (filled($this->subscribedAt) && Plans::exists($this->plan)) {
            // No paid-until date means paid by arrangement (or from before billing existed): it does not run out.
            if (blank($this->paidUntil) || Carbon::parse($this->paidUntil)->isFuture()) {
                return self::SUBSCRIBED;
            }

            return $this->daysOverdue() < (int) config('plans.billing.restrict_after_days') ? self::PAST_DUE : self::LAPSED;
        }

        if (filled($this->trialEndsAt) && Plans::exists($this->plan) && Carbon::parse($this->trialEndsAt)->isFuture()) {
            return self::TRIALING;
        }

        return self::EXPIRED;
    }

    /**
     * Calendar days since the day the paid period ended (0 on that day, and while it is still running or when there is no paid-until
     * date). Counted in whole days so "seven days late" means the same whatever hour the daily run happens to be.
     */
    public function daysOverdue(): int
    {
        if (blank($this->paidUntil) || Carbon::parse($this->paidUntil)->isFuture()) {
            return 0;
        }

        return (int) Carbon::parse($this->paidUntil)->startOfDay()->diffInDays(now()->startOfDay(), true);
    }

    public function isSuspendedForNonPayment(): bool
    {
        return $this->status === self::SUSPENDED && $this->suspendedReason === self::SUSPENDED_FOR_NON_PAYMENT;
    }

    /** Whole days left on the trial (rounded up, never negative); null when not on one. */
    public function trialDaysLeft(): ?int
    {
        if ($this->planState() !== self::TRIALING) {
            return null;
        }

        return max(0, (int) ceil(now()->floatDiffInDays(Carbon::parse($this->trialEndsAt))));
    }
}

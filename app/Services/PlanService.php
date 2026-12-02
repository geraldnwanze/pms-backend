<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Support\Plans;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * An organization's plan: how many units it may hold, where it stands (trialing, subscribed, expired) and choosing a plan.
 * Everything here is about the organization being acted for (see Tenancy).
 */
class PlanService
{
    public function __construct(private readonly AuditService $audit, private readonly Tenancy $tenancy) {}

    /** The organization as stored now: a copy held elsewhere could be out of date. */
    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->tenancy->require()->id);
    }

    public function unitsUsed(): int
    {
        return Unit::query()->count();
    }

    /** @return array<string,mixed> what the plan screen and the app's banner need */
    public function summary(?Organization $organization = null): array
    {
        $organization ??= $this->organization();
        $state = $organization->planState();
        $subscription = app(SubscriptionService::class);
        $current = $subscription->current();
        $overdue = in_array($state, [Organization::PAST_DUE, Organization::LAPSED], true) ? $organization->daysOverdue() : null;

        return [
            'plan' => $organization->plan,
            'name' => Plans::name($organization->plan),
            'state' => $state,
            'trialEndsAt' => $state === Organization::TRIALING ? $organization->trialEndsAt : null,
            'trialDaysLeft' => $organization->trialDaysLeft(),
            'units' => ['used' => $this->unitsUsed(), 'limit' => Plans::unitLimit($organization->plan)],
            'price' => $organization->plan ? Plans::all()[$organization->plan]['price'] ?? null : null,
            'currency' => config('plans.currency'),
            'modules' => Plans::modules($organization->plan),
            'canChoose' => $state === Organization::TRIALING,
            // A trial that ran out (as opposed to a subscription that was cancelled, or no plan at all).
            'trialEnded' => $state === Organization::EXPIRED && filled($organization->trialEndsAt),
            // Paying: what is subscribed, the card, the next charge, any scheduled change.
            'subscription' => $subscription->describe($current),
            'paidUntil' => $organization->paidUntil,
            'daysOverdue' => $overdue,
            'restrictsOn' => $overdue !== null && $organization->paidUntil ? Carbon::parse($organization->paidUntil)->addDays((int) config('plans.billing.restrict_after_days'))->toDateString() : null,
            'suspendsOn' => $overdue !== null && $organization->paidUntil ? Carbon::parse($organization->paidUntil)->addDays((int) config('plans.billing.suspend_after_days'))->toDateString() : null,
            'suspended' => $organization->isSuspendedForNonPayment(),
            // Whether a plan can be paid for from the app now: nothing paid yet (or it ended), and Paystack is set up.
            'canSubscribe' => $current === null && ! (filled($organization->subscribedAt) && Plans::exists($organization->plan)),
            'canChange' => $current !== null,
            'billingAvailable' => app(PaystackService::class)->platform()->configured(),
        ];
    }

    /**
     * Refuse (402) if adding this many units would break the plan: the trial has ended without a plan, or the cap would be passed.
     */
    public function assertCanAddUnits(int $adding = 1): void
    {
        $organization = $this->organization();

        $state = $organization->planState();

        abort_if($state === Organization::EXPIRED, 402, match (true) {
            ! $organization->plan => 'Choose a plan to add units.',
            filled($organization->trialEndsAt) => 'Your free trial has ended. Choose a plan to add more units.',
            default => 'Your subscription has ended. Subscribe to add more units.',
        });
        abort_if($state === Organization::LAPSED, 402, 'Your subscription payment is overdue. Update your card to add more units.');

        $limit = Plans::unitLimit($organization->plan);
        $used = $this->unitsUsed();

        abort_if($limit !== null && $used + $adding > $limit, 402,
            'Your '.Plans::name($organization->plan)." plan allows {$limit} units and you have {$used}. Upgrade your plan to add more.");
    }

    /**
     * Move to another plan. Free while on a trial (it is the plan that will be paid for afterwards); once the trial is over
     * or the organization is subscribed, changing plans is billing's job, not a button.
     *
     * @return array<string,mixed> the new summary
     */
    public function choose(User $actor, string $plan, ?array &$change = null): array
    {
        $organization = $this->organization();

        if (! Plans::exists($plan) || Plans::all()[$plan]['price'] === null) {
            throw ValidationException::withMessages(['plan' => ['That plan cannot be chosen here. Contact us for Enterprise.']]);
        }

        $state = $organization->planState();

        // Paying through us: moving between paid plans is the subscription's business (a bigger plan is charged, a smaller one waits).
        if (in_array($state, [Organization::SUBSCRIBED, Organization::PAST_DUE], true) && app(SubscriptionService::class)->current()) {
            $change = app(SubscriptionService::class)->changePlan($actor, $plan);

            return $this->summary();
        }

        abort_unless($state === Organization::TRIALING, 402,
            $state === Organization::SUBSCRIBED || $state === Organization::PAST_DUE
                ? 'Contact support to change your plan.'
                : 'Subscribe to choose a plan.');

        $limit = Plans::unitLimit($plan);
        $used = $this->unitsUsed();
        if ($limit !== null && $used > $limit) {
            throw ValidationException::withMessages(['plan' => ["You have {$used} units, more than ".Plans::name($plan)." allows ({$limit}). Remove some or choose a larger plan."]]);
        }

        $was = $organization->plan;
        $organization->forceFill(['plan' => $plan])->save();
        $this->tenancy->current()?->forceFill(['plan' => $plan])->syncOriginal();

        $this->audit->record($actor, 'edit', 'Organization', $organization->id, 'Changed plan from '.(Plans::name($was) ?? 'none').' to '.Plans::name($plan));

        return $this->summary($organization);
    }
}

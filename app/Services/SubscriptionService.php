<?php

namespace App\Services;

use App\Models\BillingCharge;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\Unit;
use App\Models\User;
use App\Support\Plans;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Monthly, card-paid subscriptions to a plan.
 *
 * The customer pays the first month at Paystack's hosted checkout, which gives us a token for their card (never the card itself).
 * A daily job ({@see self::runForCurrentOrganization()}) then charges that token each month. A charge that fails is retried on a
 * schedule, the account is restricted (no new units) once it is a week late, and suspended after two weeks until it pays. Paying
 * (with a replacement card if need be) restores everything at once.
 *
 * Everything here acts for the organization being acted for (see Tenancy). This money is the platform's own revenue, so it uses the
 * platform's Paystack account; the customers' rent will move to their own accounts separately.
 */
class SubscriptionService
{
    public const SUBSCRIBE = 'subscribe';

    public const RENEWAL = 'renewal';

    public const UPGRADE = 'upgrade';

    public const CARD = 'card';

    /** The platform's own Paystack account: customers pay *us* here, whatever Paystack account they collect their own rent into. */
    private readonly PaystackService $paystack;

    public function __construct(
        PaystackService $paystack,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
        private readonly Tenancy $tenancy,
    ) {
        $this->paystack = $paystack->platform();
    }

    // ---- reading -----------------------------------------------------------------------------------------------------

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->tenancy->require()->id);
    }

    /** The live subscription (paying, or paying late), if there is one. */
    public function current(): ?Subscription
    {
        return Subscription::query()->whereIn('status', ['active', 'past_due'])->orderByDesc('startedAt')->first();
    }

    public static function price(string $plan): int
    {
        return (int) (Plans::all()[$plan]['price'] ?? 0);
    }

    /** @return array<string,mixed>|null the subscription as the app shows it (never the card token) */
    public function describe(?Subscription $sub = null): ?array
    {
        $sub ??= $this->current();
        if (! $sub) {
            return null;
        }

        $renewing = $sub->status === 'active' && ! $sub->cancelAtPeriodEnd;

        return [
            'status' => $sub->status,
            'plan' => $sub->plan,
            'amount' => self::price($sub->plan),
            'card' => $sub->last4 ? [
                'brand' => $sub->cardBrand, 'last4' => $sub->last4, 'expMonth' => $sub->expMonth, 'expYear' => $sub->expYear,
                'bank' => $sub->bank, 'label' => $sub->cardLabel(),
            ] : null,
            'currentPeriodEnd' => $sub->currentPeriodEnd,
            'nextChargeAt' => $renewing ? $sub->currentPeriodEnd : ($sub->status === 'past_due' ? $sub->nextAttemptAt : null),
            'cancelAtPeriodEnd' => (bool) $sub->cancelAtPeriodEnd,
            'pendingPlan' => $sub->pendingPlan,
            'failedAttempts' => (int) $sub->failedAttempts,
        ];
    }

    /** @return array<int,array<string,mixed>> the most recent charges, newest first */
    public function history(int $limit = 12): array
    {
        return BillingCharge::query()->where('status', '!=', 'initiated')->orderByDesc('createdAt')->limit($limit)->get()
            ->map(fn (BillingCharge $c) => $c->only(['id', 'kind', 'plan', 'amount', 'status', 'periodStart', 'periodEnd', 'message', 'createdAt', 'paidAt']))
            ->all();
    }

    // ---- starting -----------------------------------------------------------------------------------------------------

    private function assertBuyable(string $plan): void
    {
        if (! Plans::exists($plan) || self::price($plan) <= 0) {
            throw ValidationException::withMessages(['plan' => ['That plan cannot be subscribed to here. Contact us for Enterprise.']]);
        }
    }

    private function assertUnitsFit(string $plan): void
    {
        $limit = Plans::unitLimit($plan);
        $used = Unit::query()->count();

        if ($limit !== null && $used > $limit) {
            throw ValidationException::withMessages(['plan' => ["You have {$used} units, more than ".Plans::name($plan)." allows ({$limit}). Remove some or choose a larger plan."]]);
        }
    }

    private function newReference(string $prefix): string
    {
        return $prefix.'-'.Str::upper(Str::random(18));
    }

    /** @param array<string,mixed> $extra */
    private function newCharge(Subscription $sub, string $kind, string $plan, int $amount, string $reference, array $extra = []): BillingCharge
    {
        return BillingCharge::query()->create([
            'id' => 'chg_'.Str::lower(Str::random(12)),
            'subscriptionId' => $sub->id,
            'reference' => $reference,
            'kind' => $kind,
            'plan' => $plan,
            'amount' => $amount,
            'status' => 'initiated',
            'attempt' => 1,
            'createdAt' => now()->toIso8601String(),
        ] + $extra);
    }

    /**
     * Start paying for a plan: a Paystack checkout for the first month. The card used is kept for the renewals.
     *
     * @return array{authorizationUrl:string,reference:string}
     */
    public function subscribe(User $actor, string $plan): array
    {
        abort_unless($this->paystack->configured(), 503, 'Online payments are not configured.');
        $this->assertBuyable($plan);
        abort_if($this->current() !== null, 409, 'You already have a subscription. Change your plan instead.');
        // Paid by arrangement (no subscription of ours behind it): changing that is not something to do here.
        abort_if(filled($this->organization()->subscribedAt) && Plans::exists($this->organization()->plan), 409, 'Your account is on a custom arrangement. Contact support to change it.');
        $this->assertUnitsFit($plan);

        $organization = $this->organization();
        $amount = self::price($plan);

        $sub = Subscription::query()->create([
            'id' => 'sub_'.Str::lower(Str::random(12)),
            'plan' => $plan,
            'status' => 'pending',
            'email' => $actor->email,
            'cancelAtPeriodEnd' => false,
            'failedAttempts' => 0,
            'createdAt' => now()->toIso8601String(),
        ]);
        $charge = $this->newCharge($sub, self::SUBSCRIBE, $plan, $amount, $this->newReference('SBN'));

        $result = $this->paystack->startTransaction(
            $actor->email, $amount * 100, $charge->reference,
            ['purpose' => 'subscription', 'organizationId' => $organization->id, 'subscriptionId' => $sub->id],
            ['card'],                                              // only a card can be charged again later
            (string) config('plans.billing.callback_path'),
        );

        if (! $result['ok']) {
            $charge->update(['status' => 'failed', 'message' => $result['message']]);
            $sub->update(['status' => 'cancelled']);
            abort(502, $result['message'] ?: 'Could not start the payment.');
        }

        $this->audit->record($actor, 'create', 'Subscription', $sub->id, 'Started a subscription to the '.Plans::name($plan).' plan');

        return ['authorizationUrl' => (string) $result['authorizationUrl'], 'reference' => $charge->reference];
    }

    /**
     * Start replacing the card: a small checkout that is refunded straight away. If the account was behind, the overdue month is
     * charged to the new card as soon as it is saved.
     *
     * @return array{authorizationUrl:string,reference:string}
     */
    public function startCardUpdate(User $actor): array
    {
        abort_unless($this->paystack->configured(), 503, 'Online payments are not configured.');
        $sub = $this->current();
        abort_unless($sub !== null, 409, 'There is no subscription to update the card for. Subscribe first.');

        $amount = (int) config('plans.billing.card_check_amount');
        $charge = $this->newCharge($sub, self::CARD, $sub->plan, $amount, $this->newReference('SBC'));

        $result = $this->paystack->startTransaction(
            $actor->email, $amount * 100, $charge->reference,
            ['purpose' => 'subscription-card', 'organizationId' => $this->tenancy->id(), 'subscriptionId' => $sub->id],
            ['card'],
            (string) config('plans.billing.callback_path'),
        );

        if (! $result['ok']) {
            $charge->update(['status' => 'failed', 'message' => $result['message']]);
            abort(502, $result['message'] ?: 'Could not start the card update.');
        }

        $this->audit->record($actor, 'create', 'Subscription', $sub->id, 'Started changing the subscription card');

        return ['authorizationUrl' => (string) $result['authorizationUrl'], 'reference' => $charge->reference];
    }

    // ---- finishing a checkout -------------------------------------------------------------------------------------

    public static function isBillingReference(string $reference): bool
    {
        return str_starts_with($reference, 'SBN-') || str_starts_with($reference, 'SBC-');
    }

    /**
     * Finish a checkout after the customer returns from Paystack, or when its webhook fires. Idempotent. `$actor` is null from the webhook.
     *
     * @return array{status:string,message:string}
     */
    public function complete(string $reference, ?User $actor = null): array
    {
        /** @var BillingCharge $charge */
        $charge = BillingCharge::query()->where('reference', $reference)->firstOrFail();

        if ($actor) {
            abort_unless($actor->isSuperAdmin(), 403, 'Only the account\'s superadmin can do this.');
        }

        if ($charge->status === 'success') {
            return ['status' => 'approved', 'message' => 'Payment received.'];
        }

        $tx = $this->paystack->fetchTransaction($reference);

        return $this->settle($charge, $tx);
    }

    /**
     * Apply what Paystack says about a charge. Called when the customer returns, from the webhook, and when reconciling.
     *
     * @param  array<string,mixed>|null  $tx
     * @return array{status:string,message:string}
     */
    private function settle(BillingCharge $charge, ?array $tx): array
    {
        $status = $tx['status'] ?? null;

        if ($status !== 'success') {
            if (in_array($status, ['failed', 'abandoned', 'reversed'], true) && $charge->status !== 'success') {
                $reason = $tx['gateway_response'] ?? 'The payment was not completed.';
                $sub = Subscription::query()->find($charge->subscriptionId);

                // A monthly charge that Paystack says failed counts against the account like any other failure.
                if ($charge->kind === self::RENEWAL && $sub && $charge->status === 'pending') {
                    $this->renewalFailed($sub, $charge, $reason);
                } else {
                    $this->markFailed($charge, $reason);
                }
            }

            return ['status' => $status === null ? 'pending' : 'failed', 'message' => $tx['gateway_response'] ?? 'The payment was not completed.'];
        }

        // Never trust the redirect alone: what Paystack took must be what we asked for.
        if ((int) ($tx['amount'] ?? 0) !== $charge->amount * 100) {
            Log::warning('Billing: Paystack amount does not match the charge', ['reference' => $charge->reference, 'expected' => $charge->amount * 100, 'got' => $tx['amount'] ?? null]);
            $this->markFailed($charge, 'The amount paid did not match.');

            return ['status' => 'failed', 'message' => 'The amount paid did not match.'];
        }

        $result = DB::transaction(function () use ($charge, $tx) {
            $fresh = BillingCharge::query()->lockForUpdate()->findOrFail($charge->id);
            if ($fresh->status === 'success') {
                return ['status' => 'approved', 'message' => 'Payment received.'];
            }

            /** @var Subscription $sub */
            $sub = Subscription::query()->findOrFail($fresh->subscriptionId);

            if ($fresh->kind === self::CARD) {
                return $this->finishCardUpdate($fresh, $sub, $tx);
            }

            $this->saveCard($sub, $tx);
            $this->applyPaid($sub, $fresh, now());

            return ['status' => 'approved', 'message' => 'Payment received.'];
        });

        // Behind on payments and the card has just been replaced: the overdue month goes to the new card now.
        if ($result['retry'] ?? false) {
            $this->attemptRenewal(Subscription::query()->findOrFail($charge->subscriptionId), force: true);
            unset($result['retry']);
        }

        return $result;
    }

    private function markFailed(BillingCharge $charge, string $message): void
    {
        $charge->update(['status' => 'failed', 'message' => Str::limit($message, 250, '')]);
    }

    /** Keep the card token from a successful transaction, if it can be charged again. */
    private function saveCard(Subscription $sub, array $tx): bool
    {
        $auth = $tx['authorization'] ?? [];

        if (empty($auth['authorization_code']) || empty($auth['reusable']) || ($auth['channel'] ?? 'card') !== 'card') {
            Log::info('Billing: the card cannot be charged again', ['subscription' => $sub->id]);

            return false;
        }

        $old = $sub->authorizationCode;
        $sub->forceFill([
            'authorizationCode' => $auth['authorization_code'],
            'cardBrand' => $auth['brand'] ?? $auth['card_type'] ?? null,
            'last4' => $auth['last4'] ?? null,
            'expMonth' => $auth['exp_month'] ?? null,
            'expYear' => $auth['exp_year'] ?? null,
            'bank' => $auth['bank'] ?? null,
            'signature' => $auth['signature'] ?? null,
        ])->save();

        // A replaced card is switched off at Paystack (best effort).
        if ($old && $old !== $auth['authorization_code']) {
            $this->paystack->deactivateAuthorization($old);
        }

        return true;
    }

    /** @return array{status:string,message:string} */
    private function finishCardUpdate(BillingCharge $charge, Subscription $sub, array $tx): array
    {
        $charge->update(['status' => 'success', 'paidAt' => now()->toIso8601String()]);
        $this->paystack->refund($charge->reference);                      // only a check: give the money back

        if (! $this->saveCard($sub, $tx)) {
            return ['status' => 'failed', 'message' => 'That card cannot be charged automatically. Try a different card.'];
        }

        $this->audit->record('system', 'edit', 'Subscription', $sub->id, 'Changed the subscription card to '.$sub->cardLabel(), source: 'Billing');

        return ['status' => 'approved', 'message' => 'Your card has been updated.', 'retry' => $sub->status === 'past_due'];
    }

    // ---- the money arriving ---------------------------------------------------------------------------------------

    /**
     * A charge succeeded: this month is paid. The next period starts where the last ended, or today if the account was late, and
     * the account is restored if it had been restricted or suspended for not paying.
     */
    private function applyPaid(Subscription $sub, BillingCharge $charge, Carbon $now): void
    {
        $previousEnd = $sub->currentPeriodEnd ? Carbon::parse($sub->currentPeriodEnd) : null;

        // A renewal that went through first time keeps the monthly anniversary (even if the daily run was hours late); one that
        // came after failures, a new subscription and an upgrade each start a fresh month today.
        $onTime = $charge->kind === self::RENEWAL && (int) $sub->failedAttempts === 0 && $previousEnd !== null;
        $start = $onTime ? $previousEnd->copy() : $now->copy();
        $end = $start->copy()->addMonthNoOverflow();

        $sub->forceFill([
            'plan' => $charge->plan,
            'status' => 'active',
            'currentPeriodStart' => $start->toIso8601String(),
            'currentPeriodEnd' => $end->toIso8601String(),
            'failedAttempts' => 0,
            'nextAttemptAt' => null,
            // An upgrade, or a renewal that applied the scheduled change, settles it.
            'pendingPlan' => ($charge->kind === self::UPGRADE || $charge->plan === $sub->pendingPlan) ? null : $sub->pendingPlan,
            'startedAt' => $sub->startedAt ?? $now->toIso8601String(),
        ])->save();

        $charge->forceFill([
            'status' => 'success', 'paidAt' => $now->toIso8601String(), 'periodStart' => $start->toIso8601String(),
            'periodEnd' => $end->toIso8601String(), 'message' => null,
        ])->save();

        // Any earlier subscription of this account is finished: this one replaces it.
        Subscription::query()->where('id', '!=', $sub->id)->whereIn('status', ['active', 'past_due', 'pending'])
            ->update(['status' => 'cancelled', 'cancelledAt' => $now->toIso8601String()]);

        $organization = $this->organization();
        $wasSuspended = $organization->isSuspendedForNonPayment();
        $this->updateOrganization([
            'plan' => $charge->plan,
            'subscribedAt' => $organization->subscribedAt ?: $now->toIso8601String(),
            'trialEndsAt' => null,
            'paidUntil' => $end->toIso8601String(),
            'status' => $wasSuspended ? Organization::ACTIVE : $organization->status,
            'suspendedReason' => $wasSuspended ? null : $organization->suspendedReason,
            'suspendedAt' => $wasSuspended ? null : $organization->suspendedAt,
        ]);

        $this->tell($charge, 'paid', $wasSuspended ? 'Your account is active again' : 'Payment received',
            'Thank you: '.Plans::name($charge->plan).' plan, ₦'.number_format($charge->amount).', paid until '.$end->format('j M Y').'.'
            .($wasSuspended ? ' Everything is back.' : ''));
        $this->audit->record('system', 'create', 'BillingCharge', $charge->id, 'Received ₦'.number_format($charge->amount).' for the '.Plans::name($charge->plan).' plan', source: 'Billing');
    }

    /** Update the organization row, and the copy held for this request so the two never disagree. */
    private function updateOrganization(array $attributes): void
    {
        Organization::query()->whereKey($this->tenancy->require()->id)->first()?->forceFill($attributes)->save();
        $this->tenancy->current()?->forceFill($attributes)->syncOriginal();
    }

    private function tell(BillingCharge $charge, string $event, string $title, string $body): void
    {
        $this->notifications->push([
            'id' => "billing:{$event}:{$charge->id}",
            'kind' => 'system', 'title' => $title, 'body' => $body, 'forRole' => 'superadmin', 'link' => '/plan',
        ]);
    }

    // ---- changing plan, cancelling ----------------------------------------------------------------------------------

    /**
     * Move a paying account to another plan. A bigger plan starts now: the card is charged its full price today and a new month
     * begins (nothing is credited for days left on the old one). A smaller plan takes effect at the next renewal.
     *
     * @return array<string,mixed>
     */
    public function changePlan(User $actor, string $plan): array
    {
        $this->assertBuyable($plan);
        $sub = $this->current();
        abort_unless($sub !== null, 409, 'There is no subscription to change.');
        abort_if($sub->plan === $plan && $sub->pendingPlan === null, 422, 'You are already on that plan.');

        $current = self::price($sub->plan);
        $price = self::price($plan);

        // Choosing the plan you are on again simply withdraws a scheduled downgrade.
        if ($sub->plan === $plan) {
            $sub->update(['pendingPlan' => null]);
            $this->audit->record($actor, 'edit', 'Subscription', $sub->id, 'Cancelled the scheduled plan change');

            return ['change' => 'cleared'];
        }

        $this->assertUnitsFit($plan);

        if ($price < $current) {
            $sub->update(['pendingPlan' => $plan]);
            $this->audit->record($actor, 'edit', 'Subscription', $sub->id, 'Scheduled a change to the '.Plans::name($plan).' plan at the next renewal');

            return ['change' => 'scheduled', 'at' => $sub->currentPeriodEnd];
        }

        abort_unless($sub->authorizationCode, 422, 'There is no card on file to charge. Update your card first.');

        $charge = $this->newCharge($sub, self::UPGRADE, $plan, $price, $this->newReference('SBN'));
        $result = $this->paystack->chargeAuthorization($sub->email, $price * 100, (string) $sub->authorizationCode, $charge->reference,
            ['purpose' => 'subscription-upgrade', 'organizationId' => $this->tenancy->id(), 'subscriptionId' => $sub->id]);

        if ($result['status'] === 'success') {
            DB::transaction(fn () => $this->applyPaid($sub, $charge, now()));
            $this->audit->record($actor, 'edit', 'Subscription', $sub->id, 'Upgraded to the '.Plans::name($plan).' plan');

            return ['change' => 'upgraded'];
        }

        if (in_array($result['status'], ['pending', 'unknown'], true)) {
            $charge->update(['status' => 'pending']);                          // reconciled by the daily run
            abort(502, 'We could not confirm the payment yet. Check again in a few minutes; you will not be charged twice.');
        }

        $this->markFailed($charge, $result['message'] ?? 'The card was declined.');

        throw ValidationException::withMessages(['plan' => [($result['message'] ?? 'The card was declined.').' Your plan has not changed.']]);
    }

    public function cancel(User $actor): void
    {
        $sub = $this->current();
        abort_unless($sub !== null, 409, 'There is no subscription to cancel.');

        $sub->update(['cancelAtPeriodEnd' => true, 'pendingPlan' => null]);
        $this->audit->record($actor, 'edit', 'Subscription', $sub->id, 'Cancelled the subscription at the end of the paid period');
    }

    public function resume(User $actor): void
    {
        $sub = $this->current();
        abort_unless($sub !== null && $sub->cancelAtPeriodEnd, 409, 'The subscription is not set to cancel.');

        $sub->update(['cancelAtPeriodEnd' => false]);
        $this->audit->record($actor, 'edit', 'Subscription', $sub->id, 'Resumed the subscription');
    }

    // ---- the daily run ------------------------------------------------------------------------------------------------

    /**
     * Collect what is due for the organization being acted for. Safe to run any number of times a day: a charge has one reference
     * per subscription, period and attempt, so a rerun reconciles it instead of charging again.
     *
     * @return array{charged:int,paid:int,failed:int,pending:int,cancelled:int,suspended:int,reconciled:int}
     */
    public function runForCurrentOrganization(): array
    {
        $stats = ['charged' => 0, 'paid' => 0, 'failed' => 0, 'pending' => 0, 'cancelled' => 0, 'suspended' => 0, 'reconciled' => 0];
        $stats['reconciled'] = $this->reconcile();

        $sub = $this->current();
        if (! $sub || ! $sub->currentPeriodEnd) {
            return $stats;
        }

        $end = Carbon::parse($sub->currentPeriodEnd);

        // Due on the day the period ends (not the hour), so the daily run charges on the due date itself.
        if ($end->copy()->startOfDay()->isFuture()) {
            return $stats;
        }

        if ($sub->cancelAtPeriodEnd) {
            $this->endSubscription($sub);
            $stats['cancelled']++;

            return $stats;
        }

        $due = $sub->status === 'active' || ($sub->nextAttemptAt && Carbon::parse($sub->nextAttemptAt)->isPast());
        if ($due) {
            $outcome = $this->attemptRenewal($sub);
            $stats['charged']++;
            $stats[$outcome === 'success' ? 'paid' : ($outcome === 'failed' ? 'failed' : 'pending')]++;
            $sub = $sub->fresh();
        }

        if ($sub->status === 'past_due' && $this->organization()->status === Organization::ACTIVE
            && $this->organization()->daysOverdue() >= (int) config('plans.billing.suspend_after_days')) {
            $this->suspend();
            $stats['suspended']++;
        }

        return $stats;
    }

    /** @return 'success'|'failed'|'pending' */
    private function attemptRenewal(Subscription $sub, bool $force = false): string
    {
        $end = Carbon::parse($sub->currentPeriodEnd);

        // A downgrade the customer asked for takes effect now, if their units still fit.
        $plan = $sub->plan;
        if ($sub->pendingPlan) {
            $limit = Plans::unitLimit($sub->pendingPlan);
            if ($limit === null || Unit::query()->count() <= $limit) {
                $plan = $sub->pendingPlan;
            } else {
                $this->notifications->push(['id' => "billing:downgrade-skipped:{$sub->id}:{$end->format('Ymd')}", 'kind' => 'system', 'forRole' => 'superadmin', 'link' => '/plan',
                    'title' => 'Plan change not applied', 'body' => 'You have more units than the '.Plans::name($sub->pendingPlan).' plan allows, so you stay on '.Plans::name($sub->plan).'.']);
                $sub->update(['pendingPlan' => null]);
            }
        }

        $amount = self::price($plan);
        $attempt = (int) $sub->failedAttempts + 1;
        $reference = "SBN-{$sub->id}-{$end->format('Ymd')}-{$attempt}".($force ? '-'.Str::upper(Str::random(4)) : '');

        $charge = BillingCharge::query()->where('reference', $reference)->first();
        if ($charge && $charge->status === 'success') {
            return 'success';
        }
        $charge ??= $this->newCharge($sub, self::RENEWAL, $plan, $amount, $reference, ['attempt' => $attempt]);

        if (! $sub->authorizationCode) {
            return $this->renewalFailed($sub, $charge, 'There is no card on file that can be charged.');
        }

        // A charge already sent whose answer was lost: ask Paystack what happened instead of charging again.
        if (in_array($charge->status, ['pending'], true)) {
            $this->settle($charge, $this->paystack->fetchTransaction($reference));

            return $charge->fresh()->status === 'success' ? 'success' : ($charge->fresh()->status === 'failed' ? 'failed' : 'pending');
        }

        $result = $this->paystack->chargeAuthorization($sub->email, $amount * 100, (string) $sub->authorizationCode, $reference,
            ['purpose' => 'subscription-renewal', 'organizationId' => $this->tenancy->id(), 'subscriptionId' => $sub->id]);

        if ($result['status'] === 'success') {
            DB::transaction(fn () => $this->applyPaid($sub, $charge->fresh(), now()));

            return 'success';
        }

        if (in_array($result['status'], ['pending', 'unknown'], true)) {
            $charge->update(['status' => 'pending', 'message' => $result['message']]);

            return 'pending';
        }

        return $this->renewalFailed($sub, $charge, $result['message'] ?? 'The card was declined.');
    }

    /** @return 'failed' */
    private function renewalFailed(Subscription $sub, BillingCharge $charge, string $reason): string
    {
        $this->markFailed($charge, $reason);

        $attempts = (int) $sub->failedAttempts + 1;
        $retryDays = config('plans.billing.retry_days');
        $end = Carbon::parse($sub->currentPeriodEnd);
        $next = $retryDays[$attempts - 1] ?? null;

        $sub->forceFill([
            'status' => 'past_due',
            'failedAttempts' => $attempts,
            'nextAttemptAt' => $next === null ? null : $end->copy()->startOfDay()->addDays($next)->toIso8601String(),
        ])->save();

        $restrictOn = $end->copy()->addDays((int) config('plans.billing.restrict_after_days'))->format('j M');
        $this->tell($charge, 'failed', 'Your subscription payment failed',
            "{$reason} Update your card on the Plan screen. If it is not paid by {$restrictOn} you will not be able to add units, and the account is suspended after ".config('plans.billing.suspend_after_days').' days.');

        return 'failed';
    }

    /** The paid period ended and the customer had asked to cancel: the account goes back to having no plan. */
    private function endSubscription(Subscription $sub): void
    {
        $sub->update(['status' => 'cancelled', 'cancelledAt' => now()->toIso8601String()]);
        $this->updateOrganization(['subscribedAt' => null, 'paidUntil' => null, 'trialEndsAt' => null]);

        $this->notifications->push(['id' => "billing:ended:{$sub->id}", 'kind' => 'system', 'forRole' => 'superadmin', 'link' => '/plan',
            'title' => 'Your subscription has ended', 'body' => 'Everything you have is still here, but you cannot add units until you subscribe again.']);
        $this->audit->record('system', 'edit', 'Subscription', $sub->id, 'Subscription ended after cancellation', source: 'Billing');
    }

    /** Lock the account until it pays. Its superadmin can still sign in, to pay. */
    private function suspend(): void
    {
        $this->updateOrganization(['status' => Organization::SUSPENDED, 'suspendedReason' => Organization::SUSPENDED_FOR_NON_PAYMENT, 'suspendedAt' => now()->toIso8601String(), 'suspensionNote' => null]);
        $this->audit->record('system', 'permission-change', 'Organization', $this->tenancy->id(), 'Suspended for non-payment', source: 'Billing');
        Log::warning('Billing: organization suspended for non-payment', ['organization' => $this->tenancy->id()]);
    }

    /** Charges whose answer never reached us: ask Paystack. @return int how many were settled */
    private function reconcile(): int
    {
        $settled = 0;

        foreach (BillingCharge::query()->where('status', 'pending')->whereIn('kind', [self::RENEWAL, self::UPGRADE])->get() as $charge) {
            $tx = $this->paystack->fetchTransaction($charge->reference);

            // Paystack has never heard of it a day later: the request did not arrive, so nothing was charged. Count it as a failed
            // attempt (rather than waiting for ever, which would leave the customer neither paying nor chased).
            if ($tx === null && Carbon::parse($charge->createdAt)->addDay()->isPast()) {
                $tx = ['status' => 'abandoned', 'gateway_response' => 'The payment never reached Paystack.'];
            }

            $result = $this->settle($charge, $tx);
            if ($result['status'] !== 'pending') {
                $settled++;
            }
        }

        return $settled;
    }
}

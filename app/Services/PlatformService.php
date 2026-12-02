<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BillingCharge;
use App\Models\Organization;
use App\Models\PlatformAction;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Plans;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a platform operator can see and do across customers.
 *
 * It shows the *business* of each customer (who they are, their plan, whether they pay, how big they are) and never the customer's own data:
 * no tenants, properties, payments or documents, only counts. Everything it changes is written to the operators' own log
 * ({@see PlatformAction}) and to the customer's audit trail as "Platform support", without saying which operator.
 */
class PlatformService
{
    public function __construct(
        private readonly Tenancy $tenancy,
        private readonly AuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    // ---- what changes a plan does (shared with `pms:set-plan`) -------------------------------------------------------------

    /**
     * The columns a plan "mode" sets: `plan` keeps the state as it is, `paid` marks the customer subscribed by arrangement (no card, no
     * expiry), `trial` puts it on a trial of so many days.
     *
     * @return array<string,mixed>
     */
    public static function planChanges(string $mode, ?int $days): array
    {
        return match ($mode) {
            'paid' => ['subscribedAt' => now()->toIso8601String(), 'trialEndsAt' => null, 'paidUntil' => null],
            'trial' => ['subscribedAt' => null, 'trialEndsAt' => now()->addDays((int) $days)->toIso8601String(), 'paidUntil' => null],
            default => [],
        };
    }

    // ---- reading ----------------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> the state of the whole business at a glance */
    public function overview(): array
    {
        return $this->tenancy->withoutScope(function () {
            $organizations = Organization::query()->get();
            $states = [Organization::TRIALING => 0, Organization::SUBSCRIBED => 0, Organization::PAST_DUE => 0, Organization::LAPSED => 0, Organization::EXPIRED => 0];
            $suspended = 0;
            $atRisk = [];
            $trialsEnding = [];

            foreach ($organizations as $organization) {
                $state = $organization->planState();
                $states[$state]++;
                $suspended += $organization->isActive() ? 0 : 1;

                if (in_array($state, [Organization::PAST_DUE, Organization::LAPSED], true)) {
                    $atRisk[] = ['id' => $organization->id, 'name' => $organization->name, 'state' => $state, 'daysOverdue' => $organization->daysOverdue()];
                }
                if ($state === Organization::TRIALING && ($left = $organization->trialDaysLeft()) !== null && $left <= 3) {
                    $trialsEnding[] = ['id' => $organization->id, 'name' => $organization->name, 'daysLeft' => $left];
                }
            }

            $subscriptions = Subscription::query()->whereIn('status', ['active', 'past_due'])->get(['plan', 'status', 'cancelAtPeriodEnd']);
            $since = fn (int $days) => $organizations->filter(fn (Organization $o) => $o->createdAt && Carbon::parse($o->createdAt)->gte(now()->subDays($days)))->count();

            return [
                'customers' => ['total' => $organizations->count(), 'active' => $organizations->count() - $suspended, 'suspended' => $suspended, 'byState' => $states],
                // Monthly recurring revenue: what the subscriptions that are running (not set to cancel) bring in each month, in naira.
                'mrr' => $subscriptions->where('status', 'active')->where('cancelAtPeriodEnd', false)->sum(fn (Subscription $s) => SubscriptionService::price($s->plan)),
                'payingByCard' => $subscriptions->count(),
                'atRiskAmount' => $subscriptions->where('status', 'past_due')->sum(fn (Subscription $s) => SubscriptionService::price($s->plan)),
                'collectedLast30Days' => (int) BillingCharge::query()->where('status', 'success')->whereIn('kind', ['subscribe', 'renewal', 'upgrade'])
                    ->where('paidAt', '>=', now()->subDays(30)->toIso8601String())->sum('amount'),
                'signups' => ['last7Days' => $since(7), 'last30Days' => $since(30)],
                'atRisk' => $atRisk,
                'trialsEnding' => $trialsEnding,
            ];
        });
    }

    /**
     * The customers, one row each. `$filters`: search (name, address or owner's email), state (trialing…expired), status (active|suspended),
     * page, perPage. Plan state is worked out in PHP, so the whole list is read: fine for thousands of customers, not millions.
     *
     * @param  array<string,mixed>  $filters
     * @return array{data:array<int,array<string,mixed>>,meta:array<string,int>}
     */
    public function organizations(array $filters = []): array
    {
        return $this->tenancy->withoutScope(function () use ($filters) {
            $counts = fn (string $table) => DB::table($table)->select('organizationId')->selectRaw('count(*) as n')->groupBy('organizationId')->pluck('n', 'organizationId');
            $units = $counts('units');
            $users = $counts('users');
            $owners = User::query()->where('role', 'superadmin')->whereNotNull('organizationId')->orderBy('created_at')->get(['organizationId', 'name', 'email'])->unique('organizationId')->keyBy('organizationId');

            $rows = Organization::query()->orderByDesc('createdAt')->get()->map(function (Organization $o) use ($units, $users, $owners) {
                $owner = $owners->get($o->id);
                $state = $o->planState();

                return [
                    'id' => $o->id, 'name' => $o->name, 'slug' => $o->slug, 'status' => $o->status, 'suspendedReason' => $o->suspendedReason,
                    'plan' => $o->plan, 'planName' => Plans::name($o->plan), 'state' => $state, 'trialDaysLeft' => $o->trialDaysLeft(),
                    'paidUntil' => $o->paidUntil, 'daysOverdue' => $o->daysOverdue() ?: null, 'createdAt' => $o->createdAt,
                    'units' => (int) ($units[$o->id] ?? 0), 'users' => (int) ($users[$o->id] ?? 0),
                    'ownerName' => $owner?->name, 'ownerEmail' => $owner?->email,
                    'paystack' => ['connected' => $o->hasPaystack()],
                ];
            });

            if (filled($filters['search'] ?? null)) {
                $needle = Str::lower(trim((string) $filters['search']));
                $rows = $rows->filter(fn ($r) => Str::contains(Str::lower("{$r['name']} {$r['slug']} {$r['ownerEmail']} {$r['ownerName']}"), $needle));
            }
            if (filled($filters['state'] ?? null)) {
                $rows = $rows->where('state', $filters['state']);
            }
            if (filled($filters['status'] ?? null)) {
                $rows = $rows->where('status', $filters['status']);
            }

            $perPage = max(1, min(100, (int) ($filters['perPage'] ?? 25)));
            $page = max(1, (int) ($filters['page'] ?? 1));
            $total = $rows->count();

            return [
                'data' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
                'meta' => ['total' => $total, 'page' => $page, 'perPage' => $perPage, 'pages' => max(1, (int) ceil($total / $perPage))],
            ];
        });
    }

    /** @return array<string,mixed> one customer: who, plan and billing, how big, and what has been done to it. Never its own data. */
    public function organization(string $id): array
    {
        $organization = $this->tenancy->withoutScope(fn () => Organization::query()->findOrFail($id));

        $detail = $this->tenancy->run($organization, function () use ($organization) {
            return [
                'plan' => app(PlanService::class)->summary($organization),
                'charges' => app(SubscriptionService::class)->history(24),
                'counts' => [
                    'properties' => DB::table('properties')->where('organizationId', $organization->id)->count(),
                    'units' => DB::table('units')->where('organizationId', $organization->id)->count(),
                    'tenants' => DB::table('tenants')->where('organizationId', $organization->id)->count(),
                    'users' => DB::table('users')->where('organizationId', $organization->id)->count(),
                ],
                'recentAudit' => AuditLog::query()->orderByDesc('timestamp')->limit(20)->get(['timestamp', 'action', 'entity', 'summary'])->all(),
            ];
        });

        $owners = $this->tenancy->withoutScope(fn () => User::query()->where('organizationId', $organization->id)->where('role', 'superadmin')
            ->get(['name', 'email', 'lastLoginAt', 'status'])->all());

        return [
            'id' => $organization->id, 'name' => $organization->name, 'slug' => $organization->slug, 'status' => $organization->status,
            'suspendedReason' => $organization->suspendedReason, 'suspendedAt' => $organization->suspendedAt, 'suspensionNote' => $organization->suspensionNote,
            'createdAt' => $organization->createdAt,
            'paystack' => ['connected' => $organization->hasPaystack(), 'mode' => $organization->hasPaystack() ? (str_starts_with((string) $organization->paystackSecretKey, 'sk_live_') ? 'live' : 'test') : null],
            'owners' => $owners,
            'actions' => PlatformAction::query()->where('organizationId', $organization->id)->orderByDesc('createdAt')->limit(20)->get()->all(),
        ] + $detail;
    }

    /** @return array<int,PlatformAction> */
    public function activity(int $limit = 100): array
    {
        return PlatformAction::query()->orderByDesc('createdAt')->limit($limit)->get()->all();
    }

    // ---- acting -----------------------------------------------------------------------------------------------------------

    private function organizationFor(string $id): Organization
    {
        return $this->tenancy->withoutScope(fn () => Organization::query()->findOrFail($id));
    }

    /** Record an action in the operators' log and, as "Platform support", in the customer's own audit trail. */
    private function record(?User $operator, Organization $organization, string $action, string $summary): void
    {
        PlatformAction::query()->create([
            'id' => 'pla_'.Str::lower(Str::random(12)),
            'operatorId' => $operator?->id,
            'operatorName' => $operator?->name ?? 'Command line',
            'organizationId' => $organization->id,
            'organizationName' => $organization->name,
            'action' => $action,
            'summary' => $summary,
            'createdAt' => now()->toIso8601String(),
        ]);

        $this->tenancy->run($organization, fn () => $this->audit->record('system', 'permission-change', 'Organization', $organization->id, "Platform support: {$summary}", source: 'Platform'));
    }

    /** Tell the customer's superadmin, in the app. */
    private function tell(Organization $organization, string $title, string $body): void
    {
        $this->tenancy->run($organization, fn () => $this->notifications->push(['kind' => 'system', 'title' => $title, 'body' => $body, 'forRole' => 'superadmin', 'link' => '/plan']));
    }

    public function suspend(User $operator, string $id, string $note): Organization
    {
        $organization = $this->organizationFor($id);
        abort_unless($organization->isActive(), 409, 'This customer is already suspended.');

        $organization->forceFill([
            'status' => Organization::SUSPENDED, 'suspendedReason' => Organization::SUSPENDED_BY_OPERATOR,
            'suspendedAt' => now()->toIso8601String(), 'suspensionNote' => $note,
        ])->save();

        $this->record($operator, $organization, 'suspend', "Suspended {$organization->name}: {$note}");

        return $organization;
    }

    /**
     * Let a suspended customer back in. If it was suspended for not paying and is still overdue, the daily run would suspend it again, so a
     * warning says so (and `$extendDays` can give it more time to pay in the same step).
     *
     * @return array{organization:Organization,warning:?string}
     */
    public function restore(User $operator, string $id, ?int $extendDays = null): array
    {
        $organization = $this->organizationFor($id);
        abort_if($organization->isActive(), 409, 'This customer is not suspended.');

        if ($extendDays) {
            $this->applyPaidExtension($organization, $extendDays);
        }

        $organization->forceFill(['status' => Organization::ACTIVE, 'suspendedReason' => null, 'suspendedAt' => null, 'suspensionNote' => null])->save();
        $organization = $organization->fresh();

        $this->record($operator, $organization, 'restore', "Restored {$organization->name}".($extendDays ? " and extended its paid period by {$extendDays} days" : ''));
        $this->tell($organization, 'Your account is active again', 'Platform support has restored your account. Everything is back.');

        $warning = $organization->daysOverdue() >= (int) config('plans.billing.suspend_after_days') && filled($organization->subscribedAt)
            ? 'This customer is still overdue, so it will be suspended again at the next daily run unless it pays or you extend its paid period.'
            : null;

        return ['organization' => $organization, 'warning' => $warning];
    }

    public function extendTrial(User $operator, string $id, int $days): Organization
    {
        $organization = $this->organizationFor($id);
        abort_if(in_array($organization->planState(), [Organization::SUBSCRIBED, Organization::PAST_DUE, Organization::LAPSED], true), 409,
            'This customer is paying, so extend its paid period instead of its trial.');

        $base = filled($organization->trialEndsAt) && Carbon::parse($organization->trialEndsAt)->isFuture() ? Carbon::parse($organization->trialEndsAt) : now();
        $organization->forceFill([
            'plan' => Plans::exists($organization->plan) ? $organization->plan : config('plans.trial.plan'),
            'subscribedAt' => null,
            'trialEndsAt' => $base->copy()->addDays($days)->toIso8601String(),
        ])->save();

        $this->record($operator, $organization, 'extend-trial', "Extended the trial of {$organization->name} by {$days} days");
        $this->tell($organization, 'Your trial has been extended', "Platform support gave you {$days} more days on your trial.");

        return $organization->fresh();
    }

    public function extendPaid(User $operator, string $id, int $days): Organization
    {
        $organization = $this->organizationFor($id);
        $this->applyPaidExtension($organization, $days);

        $this->record($operator, $organization, 'extend-paid', "Extended the paid period of {$organization->name} by {$days} days");
        $this->tell($organization, 'Your subscription has been extended', "Platform support gave you {$days} more days. Nothing is charged until then.");

        return $organization->fresh();
    }

    /** Move the end of the paid period on, for the organization and for its subscription, so the next charge moves with it. */
    private function applyPaidExtension(Organization $organization, int $days): void
    {
        abort_unless(filled($organization->subscribedAt) && filled($organization->paidUntil), 409, 'This customer has no paid period to extend.');

        $end = Carbon::parse($organization->paidUntil);
        $new = ($end->isFuture() ? $end : now())->copy()->addDays($days)->toIso8601String();

        $organization->forceFill(['paidUntil' => $new])->save();

        $this->tenancy->run($organization, function () use ($new) {
            Subscription::query()->whereIn('status', ['active', 'past_due'])->get()->each(fn (Subscription $s) => $s->forceFill([
                'currentPeriodEnd' => $new, 'status' => 'active', 'failedAttempts' => 0, 'nextAttemptAt' => null,
            ])->save());
        });
    }

    public function setPlan(User $operator, string $id, string $plan, string $mode, ?int $days = null): Organization
    {
        $organization = $this->organizationFor($id);

        if (! Plans::exists($plan)) {
            throw ValidationException::withMessages(['plan' => ['There is no such plan.']]);
        }
        if ($mode === 'trial' && (! $days || $days < 1)) {
            throw ValidationException::withMessages(['days' => ['A trial needs a number of days.']]);
        }

        // A customer that pays by card has a subscription behind its plan; changing the plan under it would leave the two disagreeing.
        $paysByCard = $this->tenancy->run($organization, fn () => Subscription::query()->whereIn('status', ['active', 'past_due'])->exists());
        abort_if($paysByCard, 409, 'This customer pays by card, so its plan follows its subscription. Cancel the subscription first.');

        $organization->forceFill(['plan' => $plan] + self::planChanges($mode, $days))->save();

        $this->record($operator, $organization, 'set-plan', "Set {$organization->name} to the ".Plans::name($plan).' plan'.match ($mode) {
            'paid' => ', subscribed by arrangement', 'trial' => ", on a {$days}-day trial", default => '',
        });

        return $organization->fresh();
    }
}

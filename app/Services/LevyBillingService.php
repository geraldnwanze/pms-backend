<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\LevyCharge;
use App\Models\Tenant;
use App\Models\Unit;
use App\Support\Dates;
use App\Support\Modules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns levy charges into invoices, one per unit per billing period, so nobody has to remember to.
 *
 * A charge's periods run from its own start date in steps of its cycle (not from any lease: a levy belongs to the unit).
 * A period is invoiced once it is two weeks away or under way, due on its first day. Charge figures are ANNUAL, as rent and
 * service charge are everywhere else in the app, so a period carries its share (a month is a twelfth) and twelve monthly
 * invoices add up to the annual figure exactly. Periods that ended before today are never back-billed, and the database
 * refuses a second invoice for the same charge, unit and period, so a re-run or two runs at once cannot bill twice.
 *
 * Who pays: the person named on the unit, otherwise the tenant of its current lease. A unit with neither is reported and
 * left out; it is never billed to a guess. An exempt unit is never levied.
 */
class LevyBillingService
{
    public const CYCLE_MONTHS = InvoiceGenerationService::CYCLE_MONTHS;

    public const LEAD_DAYS = InvoiceGenerationService::LEAD_DAYS;

    public function __construct(private AuditService $audit, private NotificationService $notifications) {}

    /** @return array{created:int,skipped:int,unbillable:int,log:array<int,string>} */
    public function run(bool $dryRun = false, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $out = ['created' => 0, 'skipped' => 0, 'unbillable' => 0, 'log' => []];

        if (! app(Modules::class)->enabled('levies')) {
            return $out;
        }

        foreach (LevyCharge::query()->where('active', true)->orderBy('id')->get() as $charge) {
            foreach ($this->periodsDue($charge, $today) as $period) {
                $this->billPeriod($charge, $period, $today, $dryRun, $out);
            }
        }

        return $out;
    }

    /** Whether an active charge on this property bills the units' own service-charge figure, so rent invoices must leave it out. */
    public function takesOverServiceCharge(?string $propertyId): bool
    {
        return $propertyId !== null
            && app(Modules::class)->enabled('levies')
            && LevyCharge::query()->where('propertyId', $propertyId)->where('active', true)->where('replacesServiceCharge', true)->exists();
    }

    /**
     * What the charge's next (or current) period would bill, unit by unit, without billing anything.
     *
     * @return array{period:array{start:string,end:string}|null,units:array<int,array<string,mixed>>,totals:array{billable:int,unbillable:int,amount:int}}
     */
    public function preview(LevyCharge $charge, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $period = $this->periodAt($charge, $this->firstIndexNotOver($charge, $today));

        $empty = ['period' => null, 'units' => [], 'totals' => ['billable' => 0, 'unbillable' => 0, 'amount' => 0]];
        if (! $period) {
            return $empty;
        }

        $units = $this->unitsOf($charge);
        $annuals = $this->annuals($charge, $units);
        $rows = [];
        $totals = ['billable' => 0, 'unbillable' => 0, 'amount' => 0];

        foreach ($units as $unit) {
            $annual = $annuals[$unit->id] ?? 0;
            $row = ['unitId' => $unit->id, 'unit' => $unit->code, 'annual' => $annual, 'amount' => 0, 'payer' => null, 'problem' => null];

            if ($unit->levyExempt) {
                $row['problem'] = 'exempt';
            } elseif ($annual <= 0) {
                $row['problem'] = 'no charge';
            } else {
                $row['amount'] = InvoiceGenerationService::shareOf($annual, $period);
                $payer = $this->payerFor($unit, $today);
                $row['payer'] = $payer ? ['id' => $payer->id, 'name' => $payer->name] : null;
                $row['problem'] = $payer ? null : 'no payer';
                $payer ? $totals['billable']++ : $totals['unbillable']++;
                $payer ? $totals['amount'] += $row['amount'] : null;
            }

            $rows[] = $row;
        }

        return ['period' => ['start' => $period['start']->toDateString(), 'end' => $period['end']->toDateString()], 'units' => $rows, 'totals' => $totals];
    }

    /** @param  array{created:int,skipped:int,unbillable:int,log:array<int,string>}  $out */
    private function billPeriod(LevyCharge $charge, array $period, Carbon $today, bool $dryRun, array &$out): void
    {
        $units = $this->unitsOf($charge);
        $annuals = $this->annuals($charge, $units);
        $start = $period['start']->toDateString();
        $label = $period['start']->format('j M Y').' to '.$period['end']->format('j M Y');

        foreach ($units as $unit) {
            $amount = InvoiceGenerationService::shareOf($annuals[$unit->id] ?? 0, $period);
            if ($unit->levyExempt || $amount <= 0) {
                continue;
            }

            if (Invoice::query()->where('chargeId', $charge->id)->where('unitId', $unit->id)->where('periodStart', $start)->exists()) {
                $out['skipped']++;

                continue;
            }

            $payer = $this->payerFor($unit, $today);
            if (! $payer) {
                $out['unbillable']++;
                $out['log'][] = "{$charge->name}, unit {$unit->code}: nobody to bill (name a payer or lease the unit)";

                continue;
            }

            if ($dryRun) {
                $out['created']++;
                $out['log'][] = "{$charge->name}, unit {$unit->code}: would bill {$payer->name} ₦".number_format($amount);

                continue;
            }

            $this->issue($charge, $unit, $payer, $period, $amount, $label, $today) ? $out['created']++ : $out['skipped']++;
        }
    }

    private function issue(LevyCharge $charge, Unit $unit, Tenant $payer, array $period, int $amount, string $label, Carbon $today): bool
    {
        $id = 'inv_'.Str::lower(Str::random(12));

        try {
            // Its own (nested) transaction: on Postgres a refused duplicate would otherwise poison any enclosing one.
            $invoice = DB::transaction(fn () => Invoice::query()->create([
                'id' => $id, 'code' => 'INV-'.Str::upper(substr($id, -5)),
                'kind' => 'levy', 'chargeId' => $charge->id, 'leaseId' => null,
                'unitId' => $unit->id, 'propertyId' => $unit->propertyId, 'tenantId' => $payer->id,
                'issueDate' => $today->toDateString(), 'dueDate' => $period['start']->max($today)->toDateString(),
                'lineItems' => [['id' => 'li_'.Str::lower(Str::random(10)), 'description' => "{$charge->name}, {$label}", 'type' => 'levy', 'amount' => $amount]],
                'total' => $amount, 'amountPaid' => 0, 'status' => 'unpaid', 'cycle' => $charge->cycle,
                'periodStart' => $period['start']->toDateString(), 'periodEnd' => $period['end']->toDateString(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;       // another run got there first
        }

        $this->audit->record('system', 'create', 'Invoice', $invoice->id, "Levied {$charge->name} on unit {$unit->code} ({$label})");
        $this->notifications->push([
            'kind' => 'rent',
            'title' => "{$charge->name} invoice issued",
            'body' => "Invoice {$invoice->code} for ₦".number_format($invoice->total).' is due '.Dates::friendly($invoice->dueDate).'.',
            'forUserId' => $invoice->tenantId,
            'link' => "/portal/bills/{$invoice->id}",
        ]);

        return true;
    }

    /** The person this unit's levy is addressed to: the one named on the unit, else the tenant of its current lease. */
    public function payerFor(Unit $unit, Carbon $today): ?Tenant
    {
        if ($unit->levyPayerId && ($named = Tenant::query()->find($unit->levyPayerId))) {
            return $named;
        }

        $lease = Lease::query()->where('unitId', $unit->id)->whereIn('status', LeaseService::CURRENT)->orderByDesc('startDate')->first();

        return $lease?->tenantId ? Tenant::query()->find($lease->tenantId) : null;
    }

    /** @return Collection<int,Unit> */
    private function unitsOf(LevyCharge $charge): Collection
    {
        return Unit::query()->where('propertyId', $charge->propertyId)->orderBy('id')->get();
    }

    /**
     * Each unit's ANNUAL amount under this charge's rule. An exempt unit gets nothing, and nothing is taken from the others'
     * shares on its account.
     *
     * @param  Collection<int,Unit>  $units
     * @return array<string,int> unit id => annual naira
     */
    public function annuals(LevyCharge $charge, Collection $units): array
    {
        $levied = $units->reject(fn (Unit $u) => $u->levyExempt);

        if ($charge->basis === 'budget') {
            return $this->split((int) $charge->amount, $levied->filter(fn (Unit $u) => (int) $u->sizeSqm > 0));
        }

        return $levied->mapWithKeys(fn (Unit $u) => [$u->id => max(0, match ($charge->basis) {
            'flat' => (int) $charge->amount,
            'per-sqm' => (int) $charge->amount * (int) $u->sizeSqm,
            'by-type' => (int) (($charge->typeRates ?? [])[$u->type] ?? 0),
            'unit-figure' => (int) $u->serviceCharge,
            default => 0,
        })])->all();
    }

    /**
     * A whole budget shared out by floor area, to the naira: each unit gets its proportion rounded down, and the few naira
     * left over go one each to the units with the largest remainders (ties by id), so the shares add up to the budget exactly.
     *
     * @param  Collection<int,Unit>  $units
     * @return array<string,int>
     */
    private function split(int $total, Collection $units): array
    {
        $area = (int) $units->sum('sizeSqm');
        if ($total <= 0 || $area <= 0) {
            return [];
        }

        $shares = [];
        $remainders = [];
        foreach ($units as $unit) {
            $exact = $total * (int) $unit->sizeSqm;
            $shares[$unit->id] = intdiv($exact, $area);
            $remainders[$unit->id] = $exact % $area;
        }

        $left = $total - array_sum($shares);
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $left) as $id) {
            $shares[$id]++;
        }

        return $shares;
    }

    /** @return array<int,array{index:int,start:Carbon,end:Carbon,months:int,partial:bool,fraction:float}> */
    public function periodsDue(LevyCharge $charge, Carbon $today): array
    {
        $periods = [];

        for ($k = $this->firstIndexNotOver($charge, $today); $period = $this->periodAt($charge, $k); $k++) {
            if ($period['start']->copy()->subDays(self::LEAD_DAYS)->gt($today)) {
                break;
            }

            $periods[] = $period;
        }

        return $periods;
    }

    /** Index of the first period that has not finished by $today (earlier ones are never back-billed). */
    private function firstIndexNotOver(LevyCharge $charge, Carbon $today): int
    {
        $months = self::CYCLE_MONTHS[$charge->cycle] ?? 1;
        $start = Carbon::parse($charge->startDate)->startOfDay();
        $k = max(0, intdiv(max(0, (int) $start->diffInMonths($today)), $months) - 1);

        while (($period = $this->periodAt($charge, $k)) && $period['end']->lt($today)) {
            $k++;
        }

        return $k;
    }

    /** The k-th period of the charge, or null once it lies beyond the charge's end date. */
    private function periodAt(LevyCharge $charge, int $k): ?array
    {
        $months = self::CYCLE_MONTHS[$charge->cycle] ?? null;
        if (! $months || ! $charge->startDate) {
            return null;
        }

        $first = Carbon::parse($charge->startDate)->startOfDay();
        $last = $charge->endDate ? Carbon::parse($charge->endDate)->startOfDay() : null;
        // Always counted from the start date, so a 31st doesn't drift to the 28th for good.
        $start = $first->copy()->addMonthsNoOverflow($k * $months);

        if ($last && $start->gt($last)) {
            return null;
        }

        $next = $first->copy()->addMonthsNoOverflow(($k + 1) * $months);
        $end = $next->copy()->subDay();
        $partial = $last !== null && $end->gt($last);
        $end = $partial ? $last->copy() : $end;

        return [
            'index' => $k, 'start' => $start, 'end' => $end, 'months' => $months, 'partial' => $partial,
            'fraction' => $partial ? ($start->diffInDays($end) + 1) / max(1, $start->diffInDays($next)) : 1.0,
        ];
    }
}

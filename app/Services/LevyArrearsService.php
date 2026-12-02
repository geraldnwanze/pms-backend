<?php

namespace App\Services;

use App\Models\DemandNotice;
use App\Models\Invoice;
use App\Models\LevyCharge;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Support\Dates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who owes what on levies: the arrears position per unit, a statement for one unit, and the demand notices sent for what is overdue.
 *
 * Only levy invoices are looked at (rent has its own screens). Cancelled invoices never count; what is owed on one is its total, which
 * already includes any late fee, less what has been paid. "Overdue" means the due date has passed.
 */
class LevyArrearsService
{
    /** A unit is not sent a second demand notice within this many days unless asked to be. */
    public const NOTICE_GAP_DAYS = 7;

    /** Ageing buckets by days past due; "current" is not yet due. */
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90plus'];

    public function __construct(
        private PropertyScope $scope,
        private LevyChargeService $charges,
        private AuditService $audit,
        private NotificationService $notifications,
    ) {}

    /**
     * The arrears position for the properties this user may see.
     *
     * @return array{asOf:string,summary:array<string,mixed>,byCharge:array<int,array<string,mixed>>,units:array<int,array<string,mixed>>}
     */
    public function report(User $user, ?string $propertyId = null, ?string $chargeId = null, ?Carbon $asOf = null, bool $overdueOnly = true): array
    {
        $this->authorize($user, 'view');
        $asOf = ($asOf ?? Carbon::today())->copy()->startOfDay();

        $invoices = $this->levyInvoices($user, $propertyId)
            ->when($chargeId, fn (Builder $q) => $q->where('chargeId', $chargeId))
            ->get();

        $open = $invoices->filter(fn (Invoice $i) => $this->owing($i) > 0);

        return [
            'asOf' => $asOf->toDateString(),
            'summary' => $this->summarise($invoices, $asOf),
            'byCharge' => $this->byCharge($invoices),
            'units' => $this->unitRows($open, $asOf, $overdueOnly),
        ];
    }

    /**
     * One unit's levy statement: every levy invoice with what was paid against it, the position, and the notices sent.
     *
     * @return array<string,mixed>
     */
    public function statement(User $user, string $unitId, ?Carbon $asOf = null): array
    {
        $this->authorize($user, 'view');
        $asOf = ($asOf ?? Carbon::today())->copy()->startOfDay();

        $unit = Unit::query()->findOrFail($unitId);
        abort_unless($this->scope->canSee($user, $unit->propertyId), 403, 'You can only see a statement for a property you belong to.');

        $invoices = Invoice::query()->where('kind', 'levy')->where('unitId', $unit->id)->where('status', '!=', 'cancelled')
            ->orderBy('dueDate')->orderBy('id')->get();
        $payments = Payment::query()->whereIn('invoiceId', $invoices->pluck('id')->all() ?: ['__none__'])->orderBy('paymentDate')->get();
        $names = LevyCharge::query()->whereIn('id', $invoices->pluck('chargeId')->filter()->unique()->all() ?: ['__none__'])->pluck('name', 'id');
        $payers = Tenant::query()->whereIn('id', $invoices->pluck('tenantId')->filter()->unique()->all() ?: ['__none__'])->pluck('name', 'id');

        $lines = $invoices->map(fn (Invoice $i) => [
            'id' => $i->id, 'code' => $i->code,
            'charge' => $names[$i->chargeId] ?? 'Levy',
            'periodStart' => $i->periodStart, 'periodEnd' => $i->periodEnd,
            'dueDate' => $i->dueDate, 'total' => (int) $i->total, 'penalty' => (int) $i->penalty, 'paid' => (int) $i->amountPaid,
            'owing' => $this->owing($i), 'status' => $i->status,
            'daysOverdue' => $this->daysOverdue($i, $asOf),
            'payer' => $payers[$i->tenantId] ?? null,
        ])->values();

        $open = $invoices->filter(fn (Invoice $i) => $this->owing($i) > 0);
        $currentPayer = Tenant::query()->find($open->last()?->tenantId ?? $invoices->last()?->tenantId);

        return [
            'asOf' => $asOf->toDateString(),
            'unit' => ['id' => $unit->id, 'code' => $unit->code, 'propertyId' => $unit->propertyId, 'property' => Property::query()->whereKey($unit->propertyId)->value('name')],
            'payer' => $currentPayer ? ['id' => $currentPayer->id, 'name' => $currentPayer->name] : null,
            'invoices' => $lines->all(),
            'payments' => $payments->map(fn (Payment $p) => [
                'id' => $p->id, 'invoiceId' => $p->invoiceId, 'date' => $p->paymentDate, 'amount' => (int) $p->amount,
                'method' => $p->method, 'reference' => $p->reference, 'status' => $p->status,
            ])->values()->all(),
            'totals' => [
                'billed' => (int) $invoices->sum('total'),
                'paid' => (int) $invoices->sum('amountPaid'),
                'owing' => (int) $open->sum(fn (Invoice $i) => $this->owing($i)),
                'overdue' => (int) $open->filter(fn (Invoice $i) => $this->daysOverdue($i, $asOf) > 0)->sum(fn (Invoice $i) => $this->owing($i)),
            ],
            'ageing' => $this->ageing($open, $asOf),
            'notices' => DemandNotice::query()->where('unitId', $unit->id)->orderByDesc('issuedOn')->orderByDesc('id')->get()
                ->map(fn (DemandNotice $n) => $this->noticeRow($n))->all(),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function notices(User $user, ?string $propertyId = null): array
    {
        $this->authorize($user, 'view');
        $visible = $this->scope->visibleIds($user);
        $this->assertVisible($user, $propertyId);

        return DemandNotice::query()
            ->when($propertyId, fn (Builder $q) => $q->where('propertyId', $propertyId))
            ->when(! $propertyId && $visible !== null, fn (Builder $q) => $q->whereIn('propertyId', $visible ?: ['__none__']))
            ->orderByDesc('issuedOn')->orderByDesc('id')->limit(100)->get()
            ->map(fn (DemandNotice $n) => $this->noticeRow($n))->all();
    }

    /**
     * Send a demand notice to the payer of each named unit for what is overdue on it. Units with nothing overdue, or already sent a
     * notice within the last week, are left alone and reported; `$force` sends regardless of the week.
     *
     * @param  array<int,string>  $unitIds
     * @return array{issued:int,skipped:int,results:array<int,array<string,mixed>>}
     */
    public function issueNotices(User $user, array $unitIds, ?string $note = null, bool $force = false, ?Carbon $asOf = null): array
    {
        $this->authorize($user, 'manage');
        $asOf = ($asOf ?? Carbon::today())->copy()->startOfDay();
        $results = [];

        foreach (array_values(array_unique($unitIds)) as $unitId) {
            $unit = Unit::query()->find($unitId);
            if (! $unit || ! $this->scope->canSee($user, $unit->propertyId)) {
                $results[] = ['unitId' => $unitId, 'unit' => $unit?->code, 'status' => 'skipped', 'reason' => 'not found'];

                continue;
            }

            $overdue = Invoice::query()->where('kind', 'levy')->where('unitId', $unit->id)->where('status', '!=', 'cancelled')
                ->whereNotNull('dueDate')->where('dueDate', '<', $asOf->toDateString())->get()
                ->filter(fn (Invoice $i) => $this->owing($i) > 0);

            if ($overdue->isEmpty()) {
                $results[] = ['unitId' => $unit->id, 'unit' => $unit->code, 'status' => 'skipped', 'reason' => 'nothing overdue'];

                continue;
            }

            // One notice per person: a unit whose payer changed owes each of them for their own invoices.
            foreach ($overdue->groupBy('tenantId') as $payerId => $theirs) {
                $recent = DemandNotice::query()->where('unitId', $unit->id)->where('payerId', $payerId)
                    ->where('issuedOn', '>', $asOf->copy()->subDays(self::NOTICE_GAP_DAYS)->toDateString())->exists();

                if ($recent && ! $force) {
                    $results[] = ['unitId' => $unit->id, 'unit' => $unit->code, 'status' => 'skipped', 'reason' => 'already sent this week'];

                    continue;
                }

                $notice = $this->send($user, $unit, (string) $payerId, $theirs, $note, $asOf);
                $results[] = ['unitId' => $unit->id, 'unit' => $unit->code, 'status' => 'issued', 'noticeId' => $notice->id, 'amount' => (int) $notice->amount];
            }
        }

        $issued = count(array_filter($results, fn ($r) => $r['status'] === 'issued'));

        return ['issued' => $issued, 'skipped' => count($results) - $issued, 'results' => $results];
    }

    /** @param  Collection<int,Invoice>  $invoices */
    private function send(User $user, Unit $unit, string $payerId, Collection $invoices, ?string $note, Carbon $asOf): DemandNotice
    {
        $amount = (int) $invoices->sum(fn (Invoice $i) => $this->owing($i));
        $oldest = (string) $invoices->min('dueDate');
        $id = 'dnt_'.Str::lower(Str::random(12));

        $notice = DemandNotice::query()->create([
            'id' => $id, 'code' => 'DN-'.Str::upper(substr($id, -5)),
            'propertyId' => $unit->propertyId, 'unitId' => $unit->id, 'payerId' => $payerId,
            'issuedOn' => $asOf->toDateString(), 'issuedById' => $user->id, 'amount' => $amount, 'oldestDueDate' => $oldest,
            'invoiceIds' => $invoices->pluck('id')->values()->all(), 'note' => $note ? trim($note) : null,
        ]);

        $this->audit->record($user, 'create', 'DemandNotice', $notice->id, "Demand notice {$notice->code} for unit {$unit->code}: ₦".number_format($amount).' overdue');
        $this->notifications->push([
            'kind' => 'rent',
            'title' => "Demand notice: unit {$unit->code}",
            'body' => '₦'.number_format($amount).' is overdue on '.($invoices->count() === 1 ? '1 invoice' : $invoices->count().' invoices').", the oldest due {$this->friendly($oldest)}. Please settle it.",
            'forUserId' => $payerId,
            'link' => '/portal/bills/'.$invoices->sortBy('dueDate')->first()->id,
        ]);

        return $notice;
    }

    // ---- The figures -----------------------------------------------------

    /** @return Builder<Invoice> */
    private function levyInvoices(User $user, ?string $propertyId): Builder
    {
        $visible = $this->scope->visibleIds($user);
        $this->assertVisible($user, $propertyId);

        return Invoice::query()->where('kind', 'levy')->where('status', '!=', 'cancelled')
            ->when($propertyId, fn (Builder $q) => $q->where('propertyId', $propertyId))
            ->when(! $propertyId && $visible !== null, fn (Builder $q) => $q->whereIn('propertyId', $visible ?: ['__none__']));
    }

    private function owing(Invoice $i): int
    {
        return max(0, (int) $i->total - (int) $i->amountPaid);
    }

    private function daysOverdue(Invoice $i, Carbon $asOf): int
    {
        if (! $i->dueDate) {
            return 0;
        }

        $due = Carbon::parse($i->dueDate)->startOfDay();

        return $due->lt($asOf) ? (int) $due->diffInDays($asOf) : 0;
    }

    private function bucket(int $days): string
    {
        return match (true) {
            $days <= 0 => 'current',
            $days <= 30 => 'd1_30',
            $days <= 60 => 'd31_60',
            $days <= 90 => 'd61_90',
            default => 'd90plus',
        };
    }

    /** @param  Collection<int,Invoice>  $open @return array<string,int> */
    private function ageing(Collection $open, Carbon $asOf): array
    {
        $out = array_fill_keys(self::BUCKETS, 0);
        foreach ($open as $i) {
            $out[$this->bucket($this->daysOverdue($i, $asOf))] += $this->owing($i);
        }

        return $out;
    }

    /**
     * @param  Collection<int,Invoice>  $invoices  every levy invoice in scope, paid or not
     * @return array<string,mixed>
     */
    private function summarise(Collection $invoices, Carbon $asOf): array
    {
        $open = $invoices->filter(fn (Invoice $i) => $this->owing($i) > 0);
        $due = $invoices->filter(fn (Invoice $i) => $i->dueDate && Carbon::parse($i->dueDate)->startOfDay()->lte($asOf));
        $dueTotal = (int) $due->sum('total');
        $collectedOfDue = (int) $due->sum(fn (Invoice $i) => min((int) $i->amountPaid, (int) $i->total));

        return [
            'billed' => (int) $invoices->sum('total'),
            'collected' => (int) $invoices->sum('amountPaid'),
            'outstanding' => (int) $open->sum(fn (Invoice $i) => $this->owing($i)),
            'overdue' => (int) $open->filter(fn (Invoice $i) => $this->daysOverdue($i, $asOf) > 0)->sum(fn (Invoice $i) => $this->owing($i)),
            'collectionRate' => $dueTotal > 0 ? round($collectedOfDue / $dueTotal * 100, 1) : null,
            'ageing' => $this->ageing($open, $asOf),
            'unitsOwing' => $open->pluck('unitId')->unique()->count(),
        ];
    }

    /** @param  Collection<int,Invoice>  $invoices @return array<int,array<string,mixed>> */
    private function byCharge(Collection $invoices): array
    {
        $names = LevyCharge::query()->whereIn('id', $invoices->pluck('chargeId')->filter()->unique()->all() ?: ['__none__'])->pluck('name', 'id');

        return $invoices->groupBy('chargeId')->map(fn (Collection $rows, $chargeId) => [
            'chargeId' => $chargeId, 'name' => $names[$chargeId] ?? 'Levy',
            'billed' => (int) $rows->sum('total'), 'collected' => (int) $rows->sum('amountPaid'),
            'outstanding' => (int) $rows->sum(fn (Invoice $i) => $this->owing($i)),
        ])->sortByDesc('outstanding')->values()->all();
    }

    /**
     * One row per unit and payer, the worst first.
     *
     * @param  Collection<int,Invoice>  $open  levy invoices that still owe something
     * @return array<int,array<string,mixed>>
     */
    private function unitRows(Collection $open, Carbon $asOf, bool $overdueOnly): array
    {
        $units = Unit::query()->whereIn('id', $open->pluck('unitId')->unique()->all() ?: ['__none__'])->get()->keyBy('id');
        $properties = Property::query()->whereIn('id', $open->pluck('propertyId')->unique()->all() ?: ['__none__'])->pluck('name', 'id');
        $payers = Tenant::query()->whereIn('id', $open->pluck('tenantId')->filter()->unique()->all() ?: ['__none__'])->pluck('name', 'id');
        $notices = DemandNotice::query()->whereIn('unitId', $open->pluck('unitId')->unique()->all() ?: ['__none__'])->get()->groupBy(fn ($n) => $n->unitId.'|'.$n->payerId);

        return $open->groupBy(fn (Invoice $i) => $i->unitId.'|'.$i->tenantId)->map(function (Collection $rows, string $key) use ($asOf, $units, $properties, $payers, $notices) {
            $first = $rows->first();
            $late = $rows->filter(fn (Invoice $i) => $this->daysOverdue($i, $asOf) > 0);
            $sent = $notices->get($key, collect());

            return [
                'unitId' => $first->unitId, 'unit' => $units[$first->unitId]->code ?? '—',
                'propertyId' => $first->propertyId, 'property' => $properties[$first->propertyId] ?? '—',
                'payerId' => $first->tenantId, 'payer' => $payers[$first->tenantId] ?? null,
                'outstanding' => (int) $rows->sum(fn (Invoice $i) => $this->owing($i)),
                'overdue' => (int) $late->sum(fn (Invoice $i) => $this->owing($i)),
                'invoices' => $rows->count(),
                'oldestDue' => $late->min('dueDate'),
                'daysOverdue' => (int) $late->max(fn (Invoice $i) => $this->daysOverdue($i, $asOf)),
                'ageing' => $this->ageing($rows, $asOf),
                'lastNotice' => $sent->max('issuedOn'),
                'notices' => $sent->count(),
            ];
        })->when($overdueOnly, fn (Collection $c) => $c->filter(fn ($r) => $r['overdue'] > 0))
            ->sortByDesc(fn ($r) => [$r['overdue'], $r['daysOverdue']])->values()->all();
    }

    /** @return array<string,mixed> */
    private function noticeRow(DemandNotice $n): array
    {
        return [
            'id' => $n->id, 'code' => $n->code, 'propertyId' => $n->propertyId, 'unitId' => $n->unitId,
            'unit' => Unit::query()->whereKey($n->unitId)->value('code'),
            'payer' => Tenant::query()->whereKey($n->payerId)->value('name'),
            'issuedOn' => $n->issuedOn, 'amount' => (int) $n->amount, 'oldestDueDate' => $n->oldestDueDate,
            'invoices' => count($n->invoiceIds ?? []), 'note' => $n->note,
        ];
    }

    private function friendly(string $date): string
    {
        return Dates::friendly($date);
    }

    private function assertVisible(User $user, ?string $propertyId): void
    {
        abort_if($propertyId && ! $this->scope->canSee($user, $propertyId), 403, 'You can only see a property you belong to.');
    }

    /** Looking is for those who may read charges; sending a notice is for those who may manage them. */
    private function authorize(User $user, string $mode): void
    {
        abort_unless($this->charges->mayAccessCollection($user, $mode), 403, 'This action is unauthorized.');
    }
}

<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\MeterCredit;
use App\Models\Payment;
use App\Models\Unit;
use App\Models\User;
use App\Support\Dates;
use App\Support\Modules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The credit on prepaid meters: what was paid in, what the readings have used, and what is left.
 *
 * The balance is whole naira and lives on the meter; every change to it is a row in `meter_credits` written in the same transaction and
 * under the meter's row lock (the one readings and billing take), so the balance is always the sum of its rows and two things happening at
 * once cannot lose one another. A balance may go below zero (the meter was used past its credit); the next top-up pays that off first.
 */
class MeterCreditService
{
    /** The most one top-up may be, so a slipped digit cannot put millions on a meter. */
    public const MAX_TOPUP = 10_000_000;

    /** The least a tenant may pay online in one top-up (a card payment of less is not worth the gateway's fee). */
    public const MIN_ONLINE_TOPUP = 100;

    /** The payment type of an online top-up: money for a meter, not for an invoice, so it is kept out of rent figures. */
    public const PAYMENT_TYPE = 'meter-topup';

    public const METHODS = ['cash', 'transfer', 'other'];

    public function __construct(
        private MeterService $meters,
        private AuditService $audit,
        private NotificationService $notifications,
    ) {}

    // ---- What staff do ---------------------------------------------------------------------------------------------------

    /** Credit the meter with money received outside the app (cash or a bank transfer). */
    public function topUp(User $user, string $meterId, int $amount, string $method, ?string $reference = null, ?string $note = null, ?string $date = null): Meter
    {
        abort_unless($amount > 0 && $amount <= self::MAX_TOPUP, 422, 'A top-up must be between ₦1 and ₦'.number_format(self::MAX_TOPUP).'.');
        abort_unless(in_array($method, self::METHODS, true), 422, 'Say how it was paid: cash, transfer or other.');

        $meter = $this->writable($user, $meterId);

        $locked = $this->inLock($meter->id, function (Meter $m) use ($user, $amount, $method, $reference, $note, $date) {
            $this->post($m, 'topup', $amount, [
                'method' => $method, 'reference' => $reference, 'note' => $note, 'date' => $date ?: now()->toDateString(), 'createdById' => $user->id,
            ]);
        });

        $this->audit->record($user, 'create', 'Meter', $locked->id, 'Added ₦'.number_format($amount)." credit to meter {$locked->meterNumber} ({$method})");
        $this->changed($locked);
        $this->tell($locked, 'Credit added', 'Credit of ₦'.number_format($amount)." was added to your {$locked->type} meter. It now holds ₦".number_format((int) $locked->creditBalance).'.');

        return $locked;
    }

    /** A correction: add or take away credit with a reason, for a mistake the readings and top-ups cannot put right. */
    public function adjust(User $user, string $meterId, int $amount, string $note): Meter
    {
        abort_if($amount === 0, 422, 'An adjustment cannot be ₦0.');
        abort_unless(abs($amount) <= self::MAX_TOPUP, 422, 'That adjustment is too large.');
        abort_if(trim($note) === '', 422, 'Say why the credit is being adjusted.');

        $meter = $this->writable($user, $meterId);

        $locked = $this->inLock($meter->id, function (Meter $m) use ($user, $amount, $note) {
            $this->post($m, 'adjustment', $amount, ['note' => trim($note), 'date' => now()->toDateString(), 'createdById' => $user->id]);
        });

        $this->changed($locked);
        $this->audit->record($user, 'edit', 'Meter', $locked->id, 'Adjusted credit on meter '.$locked->meterNumber.' by '.($amount > 0 ? '+' : '-').'₦'.number_format(abs($amount)).': '.trim($note));

        return $locked;
    }

    /**
     * Make a postpaid meter prepaid. Anything read but not yet billed must be billed first (it is the tenant's debt and would otherwise
     * be forgotten), and the meter needs a rate, since that is what turns credit into units. It starts with no credit.
     */
    public function switchToPrepaid(User $user, string $meterId): Meter
    {
        $meter = $this->writable($user, $meterId, requirePrepaid: false);

        return $this->switchLocked($meter->id, $user->id, $user);
    }

    /** The same switch for the command line, which acts for no user. */
    public function switchForSystem(string $meterId): Meter
    {
        return $this->switchLocked($meterId, null, null);
    }

    private function switchLocked(string $meterId, ?string $byId, ?User $user): Meter
    {
        $locked = $this->inLock($meterId, function (Meter $m) use ($byId) {
            abort_if($m->prepaid, 422, 'This meter is already prepaid.');
            abort_if((float) $m->ratePerUnit <= 0, 422, 'Set the rate per unit first: it is what turns credit into units.');
            abort_if($m->unbilledUnits > 0, 422, "Meter {$m->meterNumber} has {$m->unbilledUnits} units read but not yet billed. Bill them first, then switch it.");

            $m->forceFill(['prepaid' => true, 'creditBalance' => 0, 'billedReading' => $m->currentReading])->save();
            $this->post($m, 'opening', 0, ['note' => 'Switched to prepaid.', 'date' => now()->toDateString(), 'createdById' => $byId]);
        }, mustBePrepaid: false);

        $this->audit->record($user ?? 'system', 'edit', 'Meter', $locked->id, "Switched meter {$locked->meterNumber} to prepaid");

        return $locked;
    }

    // ---- What an online payment does -------------------------------------------------------------------------------------

    /**
     * Credit the meter with a top-up the tenant paid online, once Paystack has confirmed it. Safe to call again for the same payment
     * (the browser's return and the webhook both do): the payment is re-read under a lock and an approved one is left alone, and the
     * ledger's unique index on the payment is the backstop. Credits what was actually paid, which settle() has already limited to
     * what Paystack reports.
     */
    public function creditFromPayment(Payment $payment, ?User $actor = null, ?string $note = null): Payment
    {
        $credited = DB::transaction(function () use ($payment, $actor, $note) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'approved') {
                return [$locked, null];
            }

            $meter = $locked->meterId ? Meter::query()->whereKey($locked->meterId)->lockForUpdate()->first() : null;
            abort_unless($meter && $meter->prepaid, 422, 'This payment is for a meter that can no longer take credit. Nothing was added; contact support with the payment reference.');

            $this->post($meter, 'topup', (int) $locked->amount, [
                'method' => 'online', 'reference' => $locked->gatewayReference, 'paymentId' => $locked->id,
                'date' => $locked->paymentDate ?: now()->toDateString(), 'createdById' => $actor?->id,
            ]);

            $locked->fill([
                'status' => 'approved', 'reviewedById' => $actor?->id, 'reviewedAt' => now()->toIso8601String(),
                'verificationNotes' => $note, 'balanceAfter' => (int) $meter->refresh()->creditBalance,
            ])->save();

            return [$locked, $meter];
        });

        [$done, $meter] = $credited;
        if ($meter) {
            $this->changed($meter);
            $this->audit->record($actor ?? 'system', 'payment-approve', 'Payment', $done->id, "Online top-up {$done->code} credited ₦".number_format((int) $done->amount)." to meter {$meter->meterNumber}");
            $this->notifications->push([
                'kind' => 'payment', 'title' => 'Credit added',
                'body' => 'Your payment of ₦'.number_format((int) $done->amount)." was added to your {$meter->type} meter. It now holds ₦".number_format((int) $meter->creditBalance).'.',
                'forUserId' => $done->tenantId, 'link' => '/portal/utilities?meter='.$meter->id,
            ]);
        }

        return $done->refresh();
    }

    // ---- Moving out ------------------------------------------------------------------------------------------------------

    /**
     * When a tenancy ends, a meter that was used past its credit is the leaving tenant's debt: it is invoiced to them (one invoice for the
     * unit, a line for each meter) and the meter is brought back to nothing, in one transaction, so the next tenant does not start owing it.
     * Like the final bill for postpaid meters it is raised only when nobody else holds the unit now, and it never throws: ending a tenancy
     * must not fail because this could not run. Credit that is left over is not touched here (it is the tenant's money: see refund()).
     */
    public function settleOnMoveOut(User|string $actor, Lease $lease, ?Carbon $today = null): ?Invoice
    {
        if (! app(Modules::class)->enabled('utilities')) {
            return null;
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        try {
            if (app(UtilityBillingService::class)->responsibleLease($lease->unitId, $today)?->id !== $lease->id || $lease->holdsUnitOn($today)) {
                return null;
            }

            $invoice = DB::transaction(function () use ($actor, $lease, $today) {
                $owing = Meter::query()->where('unitId', $lease->unitId)->where('prepaid', true)->where('creditBalance', '<', 0)->orderBy('id')->lockForUpdate()->get();
                if ($owing->isEmpty()) {
                    return null;
                }

                $items = $owing->map(fn (Meter $m) => [
                    'id' => 'li_'.Str::lower(Str::random(10)), 'type' => 'utility', 'meterId' => $m->id, 'amount' => -(int) $m->creditBalance,
                    'description' => ucfirst($m->type)." meter {$m->meterNumber}: used ₦".number_format(-(int) $m->creditBalance).' past its credit',
                ])->all();

                $id = 'inv_'.Str::lower(Str::random(12));
                $invoice = Invoice::query()->create([
                    'id' => $id, 'code' => 'INV-'.Str::upper(substr($id, -5)),
                    'leaseId' => $lease->id, 'unitId' => $lease->unitId, 'propertyId' => $lease->propertyId, 'tenantId' => $lease->tenantId,
                    'issueDate' => $today->toDateString(), 'dueDate' => $today->copy()->addDays(UtilityBillingService::DUE_DAYS)->toDateString(),
                    'lineItems' => $items, 'total' => (int) collect($items)->sum('amount'), 'amountPaid' => 0, 'status' => 'unpaid', 'cycle' => 'custom',
                ]);

                foreach ($owing as $m) {
                    $this->post($m, 'settlement', -(int) $m->creditBalance, [
                        'reference' => $invoice->code, 'note' => "Used past its credit; billed to the tenant on {$invoice->code} at move-out.",
                        'date' => $today->toDateString(), 'createdById' => $actor instanceof User ? $actor->id : null,
                    ]);
                }

                return $invoice;
            });

            if ($invoice) {
                try {
                    $this->audit->record($actor, 'create', 'Invoice', $invoice->id, "Billed prepaid meter shortfall on {$invoice->code} (₦".number_format($invoice->total)."), after lease {$lease->code} ended");
                    $this->notifications->push([
                        'kind' => 'rent', 'title' => 'Final utility bill',
                        'body' => "Your tenancy has ended. Invoice {$invoice->code} for ₦".number_format($invoice->total).' covers electricity used past your meter credit and is due '.Dates::friendly($invoice->dueDate).'.',
                        'forUserId' => $invoice->tenantId, 'link' => "/portal/bills/{$invoice->id}",
                    ]);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            return $invoice;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Give credit back: money handed to the tenant outside the app (cash or a transfer), taken off the meter, with who and how on record. For
     * a tenant who is leaving and has credit left; it may be as much as the meter holds and no more.
     */
    public function refund(User $user, string $meterId, int $amount, string $method, ?string $reference = null, ?string $note = null): Meter
    {
        abort_unless($amount > 0 && $amount <= self::MAX_TOPUP, 422, 'A refund must be between ₦1 and ₦'.number_format(self::MAX_TOPUP).'.');
        abort_unless(in_array($method, self::METHODS, true), 422, 'Say how it was paid back: cash, transfer or other.');

        $meter = $this->writable($user, $meterId);

        $locked = $this->inLock($meter->id, function (Meter $m) use ($user, $amount, $method, $reference, $note) {
            abort_if($amount > (int) $m->creditBalance, 422, 'There is only ₦'.number_format(max(0, (int) $m->creditBalance)).' on this meter to give back.');
            $this->post($m, 'refund', -$amount, ['method' => $method, 'reference' => $reference, 'note' => $note, 'date' => now()->toDateString(), 'createdById' => $user->id]);
        });

        $this->audit->record($user, 'edit', 'Meter', $locked->id, 'Refunded ₦'.number_format($amount)." of credit on meter {$locked->meterNumber} ({$method})");
        $this->changed($locked);

        $tenantId = Lease::query()->where('unitId', $locked->unitId)->orderByDesc('startDate')->value('tenantId');
        if ($tenantId) {
            $this->notifications->push(['kind' => 'payment', 'title' => 'Credit refunded', 'body' => '₦'.number_format($amount)." of the credit on your {$locked->type} meter was paid back to you.", 'forUserId' => $tenantId, 'link' => '/portal/utilities']);
        }

        return $locked;
    }

    /**
     * What is left on a lease's prepaid meters, for settling up when the tenant leaves: credit to give back, or use past the credit.
     *
     * @return array<int,array<string,mixed>>
     */
    public function settlement(User $user, string $leaseId): array
    {
        // Settling up is for the staff who manage meters: a tenant can see their own property, but not what another tenant has left on a meter.
        abort_unless($this->meters->mayAccessCollection($user, 'manage'), 403, 'This action is unauthorized.');
        $lease = Lease::query()->findOrFail($leaseId);
        abort_unless(app(PropertyScope::class)->canSee($user, $lease->propertyId), 403, 'You can only see this for a property you belong to.');

        return $this->settlementOf($lease);
    }

    /**
     * The same list with no access check, for the answer to a termination the caller has already been allowed to make.
     *
     * @return array<int,array<string,mixed>>
     */
    public function settlementOf(Lease $lease): array
    {
        return Meter::query()->where('unitId', $lease->unitId)->where('prepaid', true)->orderBy('id')->get()->map(fn (Meter $m) => [
            'meterId' => $m->id, 'meterNumber' => $m->meterNumber, 'type' => $m->type, 'unitOfMeasure' => $m->unitOfMeasure,
            'balance' => (int) $m->creditBalance,
            'state' => match (true) {
                (int) $m->creditBalance > 0 => 'surplus',
                (int) $m->creditBalance < 0 => 'shortfall',
                default => 'settled',
            },
        ])->all();
    }

    // ---- What a reading does ---------------------------------------------------------------------------------------------

    /**
     * Take the use since the meter was last charged off its credit. Called by MeterService::addReading with the meter locked and the
     * new reading already stored. A first reading only sets the starting point; a reading below the starting point (a replaced or
     * misread meter) charges nothing and leaves it for a person to look at; use worth less than ₦1 waits until it adds up to more.
     */
    public function chargeUsage(Meter $meter, string $date, ?string $byId = null): void
    {
        if (! $meter->prepaid || $meter->currentReading === null) {
            return;
        }

        $from = $meter->billedReading;
        $to = (float) $meter->currentReading;

        if ($from === null) {
            $meter->forceFill(['billedReading' => $to])->save();

            return;
        }
        if ($to <= (float) $from) {
            return;
        }

        $units = round($to - (float) $from, 3);
        $amount = (int) round($units * (float) $meter->ratePerUnit);
        if ($amount < 1) {
            return;
        }

        $meter->forceFill(['billedReading' => $to, 'billedAt' => $date])->save();
        $this->post($meter, 'usage', -$amount, [
            'units' => $units, 'rate' => (float) $meter->ratePerUnit, 'fromReading' => (float) $from, 'reading' => $to, 'date' => $date, 'createdById' => $byId,
        ]);
    }

    // ---- Reading it back -------------------------------------------------------------------------------------------------

    /**
     * The meter's credit movements, newest first. Whoever can see the meter can see these: staff of its property, and the tenant who holds the unit.
     *
     * @return array<int,array<string,mixed>>
     */
    public function history(User $user, string $meterId, int $limit = 100): array
    {
        $meter = $this->meters->find($user, $meterId);

        return MeterCredit::query()->where('meterId', $meter->id)->orderByDesc('date')->orderByDesc('id')->limit(max(1, min($limit, 200)))->get()
            ->map(fn (MeterCredit $c) => [
                'id' => $c->id, 'kind' => $c->kind, 'amount' => (int) $c->amount, 'balanceAfter' => (int) $c->balanceAfter,
                'units' => $c->units, 'rate' => $c->rate, 'fromReading' => $c->fromReading, 'reading' => $c->reading,
                'date' => $c->date, 'method' => $c->method, 'reference' => $c->reference, 'note' => $c->note,
            ])->all();
    }

    // ---- Internals -------------------------------------------------------------------------------------------------------

    /** The meter, for someone who may change it, and (unless told otherwise) prepaid. */
    private function writable(User $user, string $meterId, bool $requirePrepaid = true): Meter
    {
        $meter = $this->meters->find($user, $meterId);
        $this->meters->assertMayBill($user, $meter);
        abort_if($requirePrepaid && ! $meter->prepaid, 422, 'This meter is not prepaid.');

        return $meter;
    }

    /** Run something against the meter re-read under its row lock, and return it as it is afterwards. */
    private function inLock(string $meterId, callable $work, bool $mustBePrepaid = true): Meter
    {
        return DB::transaction(function () use ($meterId, $work, $mustBePrepaid) {
            $meter = Meter::query()->whereKey($meterId)->lockForUpdate()->firstOrFail();
            if ($mustBePrepaid) {
                abort_unless($meter->prepaid, 422, 'This meter is not prepaid.');
            }
            $work($meter);

            return $meter->refresh();
        });
    }

    /** Add a movement and move the balance with it. Only call with the meter locked. */
    private function post(Meter $meter, string $kind, int $amount, array $extra = []): MeterCredit
    {
        $balance = (int) $meter->creditBalance + $amount;
        $meter->forceFill(['creditBalance' => $balance])->save();

        $id = 'mcr_'.Str::lower(Str::random(12));
        $holder = Lease::query()->where('unitId', $meter->unitId)->whereIn('status', LeaseService::CURRENT)->orderByDesc('startDate')->value('tenantId');

        return MeterCredit::query()->create($extra + [
            'id' => $id, 'meterId' => $meter->id, 'unitId' => $meter->unitId, 'propertyId' => $meter->propertyId, 'tenantId' => $holder,
            'kind' => $kind, 'amount' => $amount, 'balanceAfter' => $balance, 'date' => now()->toDateString(), 'createdAt' => now()->toIso8601String(),
        ]);
    }

    /** Let the alert service look at a meter whose credit has just changed. It never fails the change that prompted it. */
    private function changed(Meter $meter): void
    {
        try {
            app(CreditAlertService::class)->check($meter);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Tell whoever holds the unit, in the app. */
    private function tell(Meter $meter, string $title, string $body): void
    {
        $tenantId = Lease::query()->where('unitId', $meter->unitId)->whereIn('status', LeaseService::CURRENT)
            ->where('startDate', '<=', Carbon::today()->toDateString())->where('endDate', '>=', Carbon::today()->toDateString())->value('tenantId');

        if ($tenantId) {
            $this->notifications->push(['kind' => 'payment', 'title' => $title, 'body' => $body, 'forUserId' => $tenantId, 'link' => '/portal/utilities?meter='.$meter->id]);
        }
    }
}

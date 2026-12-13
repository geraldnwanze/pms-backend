<?php

namespace Tests\Feature\Meters;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\MeterCredit;
use App\Models\Notification;
use App\Services\MeterCreditService;
use App\Support\Modules;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\PmsTestCase;

/** Moving out with a prepaid meter: use past the credit is the leaver's debt, credit left is theirs to be given back. Today is 20 Nov 2026. */
class MoveOutSettlementTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
    }

    /** A prepaid electricity meter on unit_a at ₦60 a unit, last read and charged at 100. */
    private function meter(int $balance, array $over = []): Meter
    {
        return Meter::query()->create($over + [
            'id' => 'mtr_p', 'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'electricity', 'meterNumber' => 'E-100', 'unitOfMeasure' => 'kWh',
            'currentReading' => 100, 'billedReading' => 100, 'ratePerUnit' => 60, 'history' => [['date' => '2026-11-01', 'value' => 100]], 'prepaid' => true, 'creditBalance' => $balance,
        ]);
    }

    /** End the tenancy, taking closing readings: [meter id => reading]. */
    private function moveOut(array $readings = [], $as = null)
    {
        $body = $readings ? ['closingReadings' => array_map(fn ($id, $v) => ['meterId' => $id, 'value' => $v], array_keys($readings), $readings)] : [];

        return $this->as($as ?? $this->w->managerA)->postJson('/api/v1/leases/lease_a/terminate', $body);
    }

    private function balance(string $id = 'mtr_p'): int
    {
        return (int) Meter::query()->find($id)->creditBalance;
    }

    // ---- Use past the credit ---------------------------------------------------------------------------------------------

    public function test_use_past_the_credit_is_invoiced_to_the_leaving_tenant_and_the_meter_brought_back_to_nothing(): void
    {
        $this->meter(300);

        $r = $this->moveOut(['mtr_p' => 110])->assertOk()->json();                     // ₦600 used, ₦300 held: ₦300 short

        $invoice = Invoice::query()->sole();
        $this->assertSame(300, $invoice->total);
        $this->assertSame('ten_ada', $invoice->tenantId);
        $this->assertSame('lease_a', $invoice->leaseId);
        $this->assertSame('unit_a', $invoice->unitId);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame('2026-11-20', $invoice->issueDate);
        $this->assertSame('2026-12-04', $invoice->dueDate);
        $this->assertSame('utility', $invoice->lineItems[0]['type']);
        $this->assertSame('mtr_p', $invoice->lineItems[0]['meterId']);
        $this->assertSame(300, $invoice->lineItems[0]['amount']);
        $this->assertStringContainsString('E-100: used ₦300 past its credit', $invoice->lineItems[0]['description']);

        $this->assertSame(0, $this->balance(), 'the next tenant does not start owing it');
        $row = MeterCredit::query()->where('kind', 'settlement')->sole();
        $this->assertSame(300, $row->amount);
        $this->assertSame(0, $row->balanceAfter);
        $this->assertSame($invoice->code, $row->reference);
        $this->assertSame($this->w->managerA->id, $row->createdById);

        $this->assertSame(['id' => $invoice->id, 'code' => $invoice->code, 'total' => 300], $r['meta']['creditShortfall']);
        $this->assertSame('settled', $r['meta']['meterCredit'][0]['state']);
        $told = Notification::query()->where('forUserId', 'ten_ada')->where('title', 'Final utility bill')->sole();
        $this->assertStringContainsString("Invoice {$invoice->code} for ₦300", $told->body);
        $this->assertSame("/portal/bills/{$invoice->id}", $told->link);
        $this->assertSame(1, AuditLog::query()->where('summary', 'like', "Billed prepaid meter shortfall on {$invoice->code}%")->count());
    }

    public function test_every_overdrawn_meter_on_the_unit_goes_on_one_invoice_with_a_line_each(): void
    {
        $this->meter(0);
        $this->meter(0, ['id' => 'mtr_w', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3', 'ratePerUnit' => 100]);

        $this->moveOut(['mtr_p' => 110, 'mtr_w' => 105])->assertOk();                  // ₦600 and ₦500 past

        $invoice = Invoice::query()->sole();
        $this->assertSame(1_100, $invoice->total);
        $this->assertEqualsCanonicalizing(['mtr_p', 'mtr_w'], array_column($invoice->lineItems, 'meterId'));
        $this->assertSame(0, $this->balance('mtr_p') + $this->balance('mtr_w'));
        $this->assertSame(2, MeterCredit::query()->where('kind', 'settlement')->count());
    }

    public function test_a_meter_that_still_has_credit_or_exactly_none_raises_no_invoice(): void
    {
        $this->meter(600);                                                             // ₦600 used, ₦600 held: exactly nothing left
        $this->meter(5_000, ['id' => 'mtr_w', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3']);

        $r = $this->moveOut(['mtr_p' => 110])->assertOk()->json();

        $this->assertSame(0, Invoice::query()->count());
        $this->assertNull($r['meta']['creditShortfall']);
        $this->assertSame(0, MeterCredit::query()->where('kind', 'settlement')->count());
    }

    public function test_the_postpaid_final_bill_and_the_prepaid_shortfall_are_separate_invoices_each_for_its_own_meters(): void
    {
        $this->meter(0);
        $this->meter(0, ['id' => 'mtr_w', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3', 'ratePerUnit' => 100, 'prepaid' => false, 'billedReading' => 100, 'currentReading' => 100]);

        $r = $this->moveOut(['mtr_p' => 110, 'mtr_w' => 105])->assertOk()->json();

        $this->assertSame(2, Invoice::query()->count());
        $this->assertSame(500, $r['meta']['finalBill']['total'], 'the postpaid water: 5 m3 × ₦100');
        $this->assertSame(600, $r['meta']['creditShortfall']['total'], 'the prepaid electricity: 10 units × ₦60 past its credit');
        $this->assertSame(['mtr_w'], array_column(Invoice::query()->find($r['meta']['finalBill']['id'])->lineItems, 'meterId'));
        $this->assertSame(['mtr_p'], array_column(Invoice::query()->find($r['meta']['creditShortfall']['id'])->lineItems, 'meterId'));
    }

    public function test_nothing_is_raised_while_someone_else_holds_the_unit(): void
    {
        $this->meter(0);
        Lease::query()->create([
            'id' => 'lease_next', 'code' => 'LSE-N', 'unitId' => 'unit_a', 'propertyId' => 'prop_a', 'tenantId' => 'ten_bee', 'startDate' => '2026-11-01', 'endDate' => '2027-10-31',
            'rent' => 1, 'billingCycle' => 'annual', 'status' => 'active',
        ]);

        $r = $this->moveOut(['mtr_p' => 110])->assertOk()->json();

        $this->assertNull($r['meta']['creditShortfall']);
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(-600, $this->balance(), 'their use and the leaver\'s cannot be told apart, so it is left for a person');
    }

    public function test_nothing_is_raised_while_utilities_are_switched_off(): void
    {
        $this->meter(-300);
        app(Modules::class)->set('utilities', false);

        $r = $this->moveOut()->assertOk()->json();

        $this->assertNull($r['meta']['creditShortfall']);
        $this->assertSame(-300, $this->balance());
    }

    public function test_it_is_atomic_and_never_stops_the_tenancy_ending(): void
    {
        $this->meter(300);
        MeterCredit::creating(function (MeterCredit $c) {
            if ($c->kind === 'settlement') {
                throw new \RuntimeException('the ledger is unavailable');
            }
        });

        $r = $this->moveOut(['mtr_p' => 110])->assertOk()->json();

        $this->assertSame('terminated', Lease::query()->find('lease_a')->status);
        $this->assertNull($r['meta']['creditShortfall']);
        $this->assertSame(0, Invoice::query()->count(), 'no invoice without the meter being brought back, or the other way round');
        $this->assertSame(-300, $this->balance());
    }

    public function test_a_tenancy_that_is_still_running_is_not_settled(): void
    {
        $this->meter(-300);

        $invoice = app(MeterCreditService::class)->settleOnMoveOut($this->w->managerA, Lease::query()->find('lease_a'));

        $this->assertNull($invoice);
        $this->assertSame(-300, $this->balance());
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_it_cannot_bill_the_same_shortfall_twice(): void
    {
        $this->meter(300);
        $this->moveOut(['mtr_p' => 110])->assertOk();

        $again = app(MeterCreditService::class)->settleOnMoveOut($this->w->managerA, Lease::query()->find('lease_a'));

        $this->assertNull($again);
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_a_lease_that_simply_runs_out_settles_the_shortfall_too(): void
    {
        $this->meter(-300);
        Lease::query()->whereKey('lease_a')->update(['endDate' => '2026-11-19']);      // ended yesterday, still marked active

        $this->artisan('pms:refresh-statuses')->assertSuccessful();

        $this->assertSame('expired', Lease::query()->find('lease_a')->status);
        $invoice = Invoice::query()->sole();
        $this->assertSame(300, $invoice->total);
        $this->assertSame('ten_ada', $invoice->tenantId);
        $this->assertSame(0, $this->balance());
    }

    public function test_the_shortfall_is_part_of_what_the_deposit_can_be_applied_against(): void
    {
        Lease::query()->where('id', 'lease_a')->update(['securityDeposit' => 500_000]);
        $this->as($this->w->managerA)->postJson('/api/v1/leases/lease_a/deposit/receive', ['amount' => 500_000, 'method' => 'cash'])->assertCreated();
        $this->meter(0);
        $this->moveOut(['mtr_p' => 110])->assertOk();                                  // ₦600 short, invoiced

        $this->as($this->w->managerA)->postJson('/api/v1/leases/lease_a/deposit/settle', ['deductions' => [], 'applyToArrears' => true])->assertOk();

        $invoice = Invoice::query()->sole();
        $this->assertSame(600, $invoice->amountPaid);
        $this->assertSame('fully-paid', $invoice->status);
    }

    // ---- Credit that is left ---------------------------------------------------------------------------------------------

    public function test_credit_left_is_not_invoiced_or_touched_and_is_shown_as_to_be_given_back(): void
    {
        $this->meter(10_000);

        $r = $this->moveOut(['mtr_p' => 110])->assertOk()->json();                     // ₦600 used: ₦9,400 left

        $this->assertSame(9_400, $this->balance());
        $this->assertNull($r['meta']['creditShortfall']);
        $this->assertSame([['meterId' => 'mtr_p', 'meterNumber' => 'E-100', 'type' => 'electricity', 'unitOfMeasure' => 'kWh', 'balance' => 9_400, 'state' => 'surplus']], $r['meta']['meterCredit']);
    }

    public function test_staff_give_credit_back_and_it_comes_off_the_meter_with_a_record_and_a_word_to_the_tenant(): void
    {
        $this->meter(9_400);
        $this->moveOut()->assertOk();

        $r = $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/refund', ['amount' => 9_000, 'method' => 'transfer', 'reference' => 'TRF-9', 'note' => 'Paid to their account'])->assertCreated()->json('data');

        $this->assertSame(400, $r['creditBalance']);
        $row = MeterCredit::query()->where('kind', 'refund')->sole();
        $this->assertSame(-9_000, $row->amount);
        $this->assertSame(400, $row->balanceAfter);
        $this->assertSame('transfer', $row->method);
        $this->assertSame('TRF-9', $row->reference);
        $this->assertSame('Paid to their account', $row->note);
        $this->assertSame($this->w->managerA->id, $row->createdById);
        $this->assertSame(1, AuditLog::query()->where('summary', 'like', 'Refunded ₦9,000 of credit on meter E-100 (transfer)')->count());
        $told = Notification::query()->where('forUserId', 'ten_ada')->where('title', 'Credit refunded')->sole();
        $this->assertStringContainsString('₦9,000', $told->body);
    }

    public function test_a_refund_cannot_be_more_than_the_meter_holds_or_less_than_a_naira_or_by_an_unknown_means(): void
    {
        $this->meter(1_000);
        $refund = fn (array $b) => $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/refund', $b + ['method' => 'cash']);

        $refund(['amount' => 1_001])->assertStatus(422);
        $refund(['amount' => 0])->assertStatus(422);
        $refund(['amount' => -5])->assertStatus(422);
        $refund(['amount' => 10_000_001])->assertStatus(422);
        $refund(['amount' => 100, 'method' => 'bitcoin'])->assertStatus(422);
        $refund(['amount' => 12.5])->assertStatus(422);
        $this->assertSame(1_000, $this->balance());

        $refund(['amount' => 1_000])->assertCreated();
        $this->assertSame(0, $this->balance());
        $refund(['amount' => 1])->assertStatus(422);                                    // nothing left to give back
    }

    public function test_the_service_enforces_the_refund_limits_whoever_calls_it(): void
    {
        $this->meter(1_000);
        $service = app(MeterCreditService::class);
        $code = function (callable $call) {
            try {
                $call();
            } catch (HttpException $e) {
                return $e->getStatusCode();
            }

            return null;
        };

        $this->assertSame(422, $code(fn () => $service->refund($this->w->admin, 'mtr_p', 1_001, 'cash')));
        $this->assertSame(422, $code(fn () => $service->refund($this->w->admin, 'mtr_p', 0, 'cash')));
        $this->assertSame(422, $code(fn () => $service->refund($this->w->admin, 'mtr_p', 10_000_001, 'cash')));
        $this->assertSame(422, $code(fn () => $service->refund($this->w->admin, 'mtr_p', 100, 'bitcoin')));
        $this->assertSame(1_000, $this->balance());
        $this->assertNull($code(fn () => $service->refund($this->w->admin, 'mtr_p', 1_000, 'cash')));
    }

    public function test_only_staff_of_the_property_can_refund_credit_and_a_postpaid_meter_has_none(): void
    {
        $this->meter(1_000);
        $this->meter(1_000, ['id' => 'mtr_b', 'propertyId' => 'prop_b', 'unitId' => 'unit_b', 'meterNumber' => 'E-B']);
        $this->meter(0, ['id' => 'mtr_post', 'prepaid' => false, 'meterNumber' => 'POST']);
        $post = fn (string $id, $who) => $this->as($who)->postJson("/api/v1/meters/{$id}/refund", ['amount' => 100, 'method' => 'cash']);

        $post('mtr_p', $this->w->tenantUser)->assertStatus(403);
        $post('mtr_p', $this->w->stranger)->assertStatus(403);
        $post('mtr_p', $this->w->ownerA)->assertStatus(403);
        $post('mtr_b', $this->w->managerA)->assertStatus(403);
        $post('mtr_post', $this->w->managerA)->assertStatus(422);
        $post('mtr_p', $this->w->managerA)->assertCreated();
        $this->assertSame(900, $this->balance());
        $this->assertSame(1_000, $this->balance('mtr_b'));
    }

    // ---- The settlement list -------------------------------------------------------------------------------------------

    public function test_staff_see_what_is_left_on_the_leases_prepaid_meters_and_what_to_do_about_each(): void
    {
        $this->meter(9_400);
        $this->meter(-250, ['id' => 'mtr_w', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3']);
        $this->meter(0, ['id' => 'mtr_g', 'type' => 'gas', 'meterNumber' => 'G-1', 'unitOfMeasure' => 'kg']);
        $this->meter(0, ['id' => 'mtr_post', 'prepaid' => false, 'meterNumber' => 'POST']);                       // not prepaid: not listed
        $this->meter(5_000, ['id' => 'mtr_b', 'propertyId' => 'prop_b', 'unitId' => 'unit_b', 'meterNumber' => 'E-B']);   // another unit: not listed

        $rows = collect($this->as($this->w->managerA)->getJson('/api/v1/leases/lease_a/meter-settlement')->assertOk()->json('data'))->keyBy('meterId');

        $this->assertSame(['mtr_g', 'mtr_p', 'mtr_w'], $rows->keys()->sort()->values()->all());
        $this->assertSame(['balance' => 9_400, 'state' => 'surplus'], $rows['mtr_p'] ? ['balance' => $rows['mtr_p']['balance'], 'state' => $rows['mtr_p']['state']] : []);
        $this->assertSame('shortfall', $rows['mtr_w']['state']);
        $this->assertSame('settled', $rows['mtr_g']['state']);
    }

    public function test_the_settlement_list_is_for_staff_of_that_property_only(): void
    {
        $this->meter(1_000);

        $this->as($this->w->tenantUser)->getJson('/api/v1/leases/lease_a/meter-settlement')->assertStatus(403);
        $this->as($this->w->stranger)->getJson('/api/v1/leases/lease_a/meter-settlement')->assertStatus(403);
        $this->as($this->w->managerA)->getJson('/api/v1/leases/lease_b/meter-settlement')->assertStatus(403);
        $this->as($this->w->managerA)->getJson('/api/v1/leases/nope/meter-settlement')->assertStatus(404);
        $this->as($this->w->admin)->getJson('/api/v1/leases/lease_b/meter-settlement')->assertOk();
    }
}

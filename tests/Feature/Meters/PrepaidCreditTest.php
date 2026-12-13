<?php

namespace Tests\Feature\Meters;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Meter;
use App\Models\MeterCredit;
use App\Models\Notification;
use App\Models\Tenant;
use App\Services\MeterCreditService;
use App\Services\UtilityBillingService;
use App\Support\Modules;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\PmsTestCase;
use Tests\Support\World;

/** Prepaid meters: a credit balance that top-ups add to and readings take from, and what a tenant can see of it. Today is 20 Nov 2026. */
class PrepaidCreditTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
    }

    /** A prepaid electricity meter on unit_a at ₦60 a unit, last read at 100. */
    private function meter(array $over = []): Meter
    {
        return Meter::query()->create($over + [
            'id' => 'mtr_p', 'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'electricity', 'meterNumber' => 'E-100',
            'unitOfMeasure' => 'kWh', 'previousReading' => null, 'currentReading' => 100, 'billedReading' => 100, 'ratePerUnit' => 60,
            'history' => [['date' => '2026-11-01', 'value' => 100]], 'prepaid' => true, 'creditBalance' => 0,
        ]);
    }

    private function read(float $value, string $date = '2026-11-20', string $id = 'mtr_p', $as = null)
    {
        return $this->as($as ?? $this->w->managerA)->postJson("/api/v1/meters/{$id}/readings", ['value' => $value, 'date' => $date]);
    }

    private function topUp(int $amount, array $extra = [], string $id = 'mtr_p', $as = null)
    {
        return $this->as($as ?? $this->w->managerA)->postJson("/api/v1/meters/{$id}/credit", array_merge(['amount' => $amount, 'method' => 'cash'], $extra));
    }

    private function balance(string $id = 'mtr_p'): int
    {
        return (int) Meter::query()->find($id)->creditBalance;
    }

    // ---- New meters ----------------------------------------------------------------------------------------------------

    public function test_a_new_meter_is_prepaid_with_no_credit_whatever_the_client_sends(): void
    {
        $r = $this->as($this->w->managerA)->postJson('/api/v1/meters', [
            'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'electricity', 'meterNumber' => 'NEW-1', 'unitOfMeasure' => 'kWh',
            'currentReading' => 500, 'ratePerUnit' => 55, 'prepaid' => false, 'creditBalance' => 999_999,
        ])->assertCreated()->json('data');

        $this->assertTrue($r['prepaid']);
        $this->assertSame(0, $r['creditBalance']);
        $this->assertSame(500.0, (float) Meter::query()->find($r['id'])->billedReading, 'the reading it arrives with is its starting point');
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_credit_cannot_be_edited_directly(): void
    {
        $this->meter();

        $this->as($this->w->managerA)->putJson('/api/v1/meters/mtr_p', ['creditBalance' => 1_000_000, 'prepaid' => false, 'ratePerUnit' => 70])->assertOk();

        $m = Meter::query()->find('mtr_p');
        $this->assertSame(0, (int) $m->creditBalance);
        $this->assertTrue($m->prepaid);
        $this->assertSame(70.0, $m->ratePerUnit, 'the rate may be changed; the money may not');
    }

    // ---- Readings use the credit ---------------------------------------------------------------------------------------

    public function test_a_reading_takes_the_use_since_the_last_one_off_the_credit_at_the_rate(): void
    {
        $this->meter(['creditBalance' => 10_000]);

        $this->read(120)->assertCreated();                                // 20 units × ₦60

        $this->assertSame(8_800, $this->balance());
        $row = MeterCredit::query()->where('kind', 'usage')->sole();
        $this->assertSame(-1_200, $row->amount);
        $this->assertSame(8_800, $row->balanceAfter);
        $this->assertSame(20.0, $row->units);
        $this->assertSame(60.0, $row->rate);
        $this->assertSame(100.0, $row->fromReading);
        $this->assertSame(120.0, $row->reading);
        $this->assertSame('2026-11-20', $row->date);
        $this->assertSame($this->w->managerA->id, $row->createdById);
        $this->assertSame('ten_ada', $row->tenantId);
        $this->assertSame(120.0, Meter::query()->find('mtr_p')->billedReading);
    }

    public function test_each_reading_charges_only_the_use_since_the_last_charge(): void
    {
        $this->meter(['creditBalance' => 10_000]);

        $this->read(120, '2026-11-10');
        $this->read(130, '2026-11-20');

        $this->assertSame(10_000 - 1_200 - 600, $this->balance());
        $this->assertSame([1_200, 600], MeterCredit::query()->where('kind', 'usage')->orderBy('date')->pluck('amount')->map(fn ($a) => -$a)->all());
    }

    public function test_the_first_reading_of_a_meter_only_sets_the_starting_point(): void
    {
        $this->meter(['currentReading' => null, 'billedReading' => null, 'history' => [], 'creditBalance' => 5_000]);

        $this->read(4_000)->assertCreated();

        $this->assertSame(5_000, $this->balance(), 'a meter that has only just been read has not used anything yet');
        $this->assertSame(0, MeterCredit::query()->count());
        $this->assertSame(4_000.0, Meter::query()->find('mtr_p')->billedReading);

        $this->read(4_010, '2026-11-21');
        $this->assertSame(5_000 - 600, $this->balance());
    }

    public function test_a_reading_below_the_last_charge_charges_nothing_and_leaves_the_starting_point(): void
    {
        $this->meter(['creditBalance' => 5_000]);

        $this->read(90)->assertCreated();                                // a replaced or misread meter

        $this->assertSame(5_000, $this->balance());
        $this->assertSame(0, MeterCredit::query()->count());
        $this->assertSame(100.0, Meter::query()->find('mtr_p')->billedReading, 'so use from there is still charged once it passes it');

        $this->read(110, '2026-11-21');
        $this->assertSame(5_000 - 600, $this->balance());
    }

    public function test_use_worth_less_than_a_naira_waits_until_it_adds_up(): void
    {
        $this->meter(['creditBalance' => 1_000, 'ratePerUnit' => 0.4]);

        $this->read(101);                                                 // ₦0.40: not charged yet
        $this->assertSame(1_000, $this->balance());
        $this->assertSame(100.0, Meter::query()->find('mtr_p')->billedReading);

        $this->read(103, '2026-11-21');                                   // 3 units in all: ₦1.20
        $this->assertSame(999, $this->balance());
        $this->assertSame(103.0, Meter::query()->find('mtr_p')->billedReading);
    }

    public function test_a_prepaid_meter_with_no_rate_cannot_be_read_because_the_use_could_not_be_charged(): void
    {
        $this->meter(['ratePerUnit' => null, 'creditBalance' => 1_000]);

        $this->read(120)->assertStatus(422);

        $this->assertSame(100.0, Meter::query()->find('mtr_p')->currentReading, 'nothing was stored');
    }

    public function test_use_past_the_credit_leaves_the_balance_below_zero_and_the_next_top_up_pays_it_off_first(): void
    {
        $this->meter(['creditBalance' => 300]);

        $this->read(110);                                                 // ₦600 used, ₦300 held

        $this->assertSame(-300, $this->balance());
        $meter = Meter::query()->find('mtr_p');
        $this->assertSame('out', $meter->creditState);
        $this->assertSame(0.0, $meter->remainingUnits, 'nothing is left to use, and the debt is not shown as negative units');

        $this->topUp(1_000);
        $this->assertSame(700, $this->balance());
    }

    // ---- Topping up ----------------------------------------------------------------------------------------------------

    public function test_staff_credit_a_meter_and_it_is_recorded_audited_and_the_tenant_told(): void
    {
        $this->meter(['creditBalance' => 100]);

        $r = $this->topUp(5_000, ['reference' => 'TRF-77', 'note' => 'Paid at the office', 'date' => '2026-11-19'])->assertCreated()->json('data');

        $this->assertSame(5_100, $r['creditBalance']);
        $row = MeterCredit::query()->where('kind', 'topup')->sole();
        $this->assertSame(5_000, $row->amount);
        $this->assertSame(5_100, $row->balanceAfter);
        $this->assertSame('cash', $row->method);
        $this->assertSame('TRF-77', $row->reference);
        $this->assertSame('Paid at the office', $row->note);
        $this->assertSame('2026-11-19', $row->date);
        $this->assertSame(1, AuditLog::query()->where('entity', 'Meter')->where('summary', 'like', '%₦5,000 credit%')->count());

        $told = Notification::query()->where('forUserId', 'ten_ada')->where('title', 'Credit added')->sole();
        $this->assertStringContainsString('₦5,000', $told->body);
        $this->assertStringContainsString('₦5,100', $told->body);
        $this->assertSame('/portal/utilities?meter=mtr_p', $told->link);
    }

    public function test_a_top_up_must_be_a_sensible_amount_paid_in_a_known_way(): void
    {
        $this->meter();

        $this->topUp(0)->assertStatus(422);
        $this->topUp(-5)->assertStatus(422);
        $this->topUp(10_000_001)->assertStatus(422);
        $this->topUp(100, ['method' => 'bitcoin'])->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/credit', ['amount' => 100])->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/credit', ['amount' => 12.5, 'method' => 'cash'])->assertStatus(422);

        $this->assertSame(0, $this->balance());
        $this->topUp(10_000_000)->assertCreated();
    }

    public function test_a_postpaid_meter_has_no_credit_to_top_up(): void
    {
        $this->meter(['prepaid' => false]);

        $this->topUp(1_000)->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/adjust', ['amount' => 5, 'note' => 'x'])->assertStatus(422);
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_only_staff_of_the_property_can_change_credit(): void
    {
        $this->meter();
        $this->meter(['id' => 'mtr_b', 'propertyId' => 'prop_b', 'unitId' => 'unit_b', 'meterNumber' => 'E-B']);

        $this->topUp(100, [], 'mtr_p', $this->w->managerA)->assertCreated();
        $this->topUp(100, [], 'mtr_p', $this->w->admin)->assertCreated();
        $this->topUp(100, [], 'mtr_b', $this->w->managerA)->assertStatus(403);       // another property
        $this->topUp(100, [], 'mtr_p', $this->w->tenantUser)->assertStatus(403);     // a tenant cannot credit their own meter
        $this->topUp(100, [], 'mtr_p', $this->w->stranger)->assertStatus(403);
        $this->topUp(100, [], 'mtr_p', $this->w->ownerA)->assertStatus(403);
        $this->as($this->w->tenantUser)->postJson('/api/v1/meters/mtr_p/adjust', ['amount' => 1000, 'note' => 'please'])->assertStatus(403);

        $this->assertSame(200, $this->balance());
        $this->assertSame(0, $this->balance('mtr_b'));
    }

    public function test_an_adjustment_needs_a_reason_and_can_go_either_way(): void
    {
        $this->meter(['creditBalance' => 1_000]);
        $adjust = fn (array $b) => $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/adjust', $b);

        $adjust(['amount' => 500])->assertStatus(422);
        $adjust(['amount' => 500, 'note' => '   '])->assertStatus(422);
        $adjust(['amount' => 0, 'note' => 'nothing'])->assertStatus(422);
        $adjust(['amount' => 10_000_001, 'note' => 'too big'])->assertStatus(422);

        $adjust(['amount' => -300, 'note' => 'Charged twice by mistake'])->assertCreated();
        $adjust(['amount' => 50, 'note' => 'Goodwill'])->assertCreated();

        $this->assertSame(750, $this->balance());
        $this->assertEqualsCanonicalizing([-300, 50], MeterCredit::query()->where('kind', 'adjustment')->pluck('amount')->all());
        $this->assertSame(2, AuditLog::query()->where('entity', 'Meter')->where('summary', 'like', 'Adjusted credit%')->count());
    }

    public function test_a_top_up_builds_on_what_another_writer_stored_not_on_a_stale_copy(): void
    {
        $meter = $this->meter(['creditBalance' => 1_000]);
        $stale = Meter::query()->find('mtr_p');                           // read before the other writer

        Meter::query()->whereKey('mtr_p')->update(['creditBalance' => 4_000]);   // somebody else credits it meanwhile

        $this->topUp(500)->assertCreated();

        $this->assertSame(4_500, $this->balance());
        $this->assertSame(4_500, MeterCredit::query()->sole()->balanceAfter);
        $this->assertSame(1_000, (int) $stale->creditBalance);
    }

    public function test_the_balance_is_always_the_sum_of_its_rows(): void
    {
        $this->meter();
        $this->topUp(5_000);
        $this->read(120);
        $this->topUp(1_000, ['method' => 'transfer']);
        $this->read(135, '2026-11-21');
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/adjust', ['amount' => -200, 'note' => 'fix']);

        $this->assertSame((int) MeterCredit::query()->sum('amount'), $this->balance());
        $this->assertSame(5_000 - 1_200 + 1_000 - 900 - 200, $this->balance());
    }

    // ---- What can be seen ----------------------------------------------------------------------------------------------

    public function test_a_tenant_sees_what_is_left_on_their_meter_in_units_and_days(): void
    {
        // 30 units a day for ten days, ₦60 a unit, ₦9,000 left = 150 units = 5 days.
        $this->meter(['creditBalance' => 9_000, 'currentReading' => 400, 'billedReading' => 400, 'history' => [['date' => '2026-11-10', 'value' => 100], ['date' => '2026-11-20', 'value' => 400]]]);

        $m = collect($this->as($this->w->tenantUser)->getJson('/api/v1/meters')->assertOk()->json('data'))->firstWhere('id', 'mtr_p');

        $this->assertSame(9_000, $m['creditBalance']);
        $this->assertEquals(150.0, $m['remainingUnits']);
        $this->assertEquals(30.0, $m['dailyUse']);
        $this->assertSame(5, $m['daysLeft']);
        $this->assertSame('ok', $m['creditState']);
        $this->assertSame('2026-11-20', $m['creditAsOf']);
    }

    public function test_credit_is_low_when_it_is_expected_to_run_out_within_three_days_and_out_when_spent(): void
    {
        $history = [['date' => '2026-11-10', 'value' => 100], ['date' => '2026-11-20', 'value' => 400]];     // 30 units a day
        $state = fn (int $balance) => Meter::query()->find($this->meter(['id' => 'mtr_'.$balance, 'creditBalance' => $balance, 'history' => $history, 'currentReading' => 400])->id)->creditState;

        $this->assertSame('ok', $state(5_400));       // 90 units: 3 days
        $this->assertSame('low', $state(5_340));      // 89 units: 2 days
        $this->assertSame('low', $state(60));
        $this->assertSame('out', $state(0));
        $this->assertSame('out', $state(-50));
    }

    public function test_days_left_cannot_be_told_without_two_readings_and_a_postpaid_meter_has_no_credit_figures(): void
    {
        $one = Meter::query()->find($this->meter(['id' => 'mtr_one', 'creditBalance' => 6_000])->id);
        $this->assertSame(100.0, $one->remainingUnits);
        $this->assertNull($one->dailyUse);
        $this->assertNull($one->daysLeft);
        $this->assertSame('ok', $one->creditState, 'not enough readings to say it is low');

        $post = Meter::query()->find($this->meter(['id' => 'mtr_post', 'prepaid' => false, 'creditBalance' => 0])->id);
        foreach (['remainingUnits', 'dailyUse', 'daysLeft', 'creditState', 'creditAsOf'] as $field) {
            $this->assertNull($post->{$field}, "{$field} is for prepaid meters only");
        }
    }

    public function test_recent_use_is_measured_over_the_last_thirty_days_only(): void
    {
        $this->meter(['creditBalance' => 6_000, 'currentReading' => 1_300, 'history' => [
            ['date' => '2026-06-01', 'value' => 0], ['date' => '2026-10-21', 'value' => 1_000], ['date' => '2026-11-20', 'value' => 1_300],
        ]]);

        $this->assertSame(10.0, Meter::query()->find('mtr_p')->dailyUse, '300 units over the last 30 days, not 1,300 over half a year');
    }

    public function test_the_history_lists_top_ups_and_use_newest_first_for_staff_and_the_tenant(): void
    {
        $this->meter(['creditBalance' => 5_000]);
        $this->read(120, '2026-11-18');
        $this->topUp(2_000, ['date' => '2026-11-19']);

        foreach ([$this->w->managerA, $this->w->tenantUser] as $who) {
            $rows = $this->as($who)->getJson('/api/v1/meters/mtr_p/credit-history')->assertOk()->json('data');

            $this->assertSame(['topup', 'usage'], array_column($rows, 'kind'));
            $this->assertSame([2_000, -1_200], array_column($rows, 'amount'));
            $this->assertSame([5_800, 3_800], array_column($rows, 'balanceAfter'));
            $this->assertEquals(20.0, $rows[1]['units']);
        }
    }

    public function test_nobody_reads_the_credit_of_a_meter_that_is_not_theirs(): void
    {
        $this->meter();
        $this->meter(['id' => 'mtr_b', 'propertyId' => 'prop_b', 'unitId' => 'unit_b', 'meterNumber' => 'E-B']);

        $this->as($this->w->tenantUser)->getJson('/api/v1/meters/mtr_b/credit-history')->assertStatus(403);
        $this->as($this->w->managerA)->getJson('/api/v1/meters/mtr_b/credit-history')->assertStatus(403);
        $this->as($this->w->stranger)->getJson('/api/v1/meters/mtr_p/credit-history')->assertStatus(403);
        $this->as($this->w->admin)->getJson('/api/v1/meters/mtr_b/credit-history')->assertOk();
        $this->as($this->w->managerA)->getJson('/api/v1/meters/nope/credit-history')->assertStatus(404);
    }

    public function test_the_history_is_limited_to_what_was_asked_for(): void
    {
        $this->meter();
        foreach (range(1, 5) as $i) {
            $this->topUp($i * 100);
        }

        $this->assertCount(5, $this->as($this->w->managerA)->getJson('/api/v1/meters/mtr_p/credit-history')->json('data'));
        $this->assertCount(2, $this->as($this->w->managerA)->getJson('/api/v1/meters/mtr_p/credit-history?limit=2')->json('data'));
        $this->as($this->w->managerA)->getJson('/api/v1/meters/mtr_p/credit-history?limit=500')->assertStatus(422);
    }

    // ---- Switching a postpaid meter over -------------------------------------------------------------------------------

    public function test_a_meter_with_nothing_left_to_bill_can_be_switched_and_starts_with_no_credit(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 250, 'currentReading' => 250, 'creditBalance' => 0]);

        $r = $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/prepaid')->assertOk()->json('data');

        $this->assertTrue($r['prepaid']);
        $this->assertSame(0, $r['creditBalance']);
        $this->assertSame(250.0, Meter::query()->find('mtr_p')->billedReading);
        $this->assertSame(['opening'], MeterCredit::query()->pluck('kind')->all());
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/prepaid')->assertStatus(422);       // already prepaid
    }

    public function test_a_meter_with_use_not_yet_billed_must_be_billed_first(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 250]);

        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/prepaid')->assertStatus(422);

        $this->assertFalse(Meter::query()->find('mtr_p')->prepaid);
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_a_meter_with_no_rate_cannot_be_switched(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 100, 'ratePerUnit' => null]);

        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/prepaid')->assertStatus(422);
    }

    public function test_only_staff_of_the_property_can_switch_a_meter(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 100]);

        $this->as($this->w->tenantUser)->postJson('/api/v1/meters/mtr_p/prepaid')->assertStatus(403);
        $this->as($this->w->stranger)->postJson('/api/v1/meters/mtr_p/prepaid')->assertStatus(403);
        $this->assertFalse(Meter::query()->find('mtr_p')->prepaid);
    }

    public function test_the_command_switches_clean_meters_and_leaves_the_rest_with_the_reason(): void
    {
        $this->meter(['id' => 'm_clean', 'prepaid' => false, 'billedReading' => 100, 'currentReading' => 100, 'meterNumber' => 'CLEAN']);
        $this->meter(['id' => 'm_owing', 'prepaid' => false, 'billedReading' => 100, 'currentReading' => 150, 'meterNumber' => 'OWING']);
        $this->meter(['id' => 'm_norate', 'prepaid' => false, 'billedReading' => 100, 'currentReading' => 100, 'ratePerUnit' => 0, 'meterNumber' => 'NORATE']);

        $this->artisan('pms:switch-meters-to-prepaid')
            ->expectsOutputToContain('left postpaid: meter OWING')
            ->expectsOutputToContain('left postpaid: meter NORATE')
            ->expectsOutputToContain('Meters: 1 switched, 2 left postpaid.')
            ->assertSuccessful();

        $this->assertTrue(Meter::query()->find('m_clean')->prepaid);
        $this->assertFalse(Meter::query()->find('m_owing')->prepaid);
        $this->assertFalse(Meter::query()->find('m_norate')->prepaid);
    }

    public function test_with_bill_first_the_unbilled_use_is_invoiced_and_then_the_meter_switched(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 150]);

        $this->artisan('pms:switch-meters-to-prepaid', ['--bill-first' => true])->assertSuccessful();

        $invoice = Invoice::query()->sole();
        $this->assertSame(3_000, $invoice->total);                         // 50 units × ₦60
        $this->assertSame('ten_ada', $invoice->tenantId);
        $meter = Meter::query()->find('mtr_p');
        $this->assertTrue($meter->prepaid);
        $this->assertSame(150.0, $meter->billedReading);
        $this->assertSame(0, (int) $meter->creditBalance);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 150]);

        $this->artisan('pms:switch-meters-to-prepaid', ['--bill-first' => true, '--dry-run' => true])->expectsOutputToContain('[dry run]')->assertSuccessful();

        $this->assertSame(0, Invoice::query()->count());
        $this->assertFalse(Meter::query()->find('mtr_p')->prepaid);
    }

    public function test_the_command_does_nothing_while_utilities_are_switched_off(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 100]);
        app(Modules::class)->set('utilities', false);

        $this->artisan('pms:switch-meters-to-prepaid')->expectsOutputToContain('switched off')->assertSuccessful();

        $this->assertFalse(Meter::query()->find('mtr_p')->prepaid);
    }

    public function test_the_command_works_in_each_organization_in_its_own_books(): void
    {
        $this->meter(['prepaid' => false, 'billedReading' => 100, 'currentReading' => 100]);
        $other = World::organization('org_b', 'Other Estates');
        app(Tenancy::class)->run($other, fn () => Meter::query()->create([
            'id' => 'mtr_o', 'propertyId' => 'prop_o', 'unitId' => 'unit_o', 'type' => 'water', 'meterNumber' => 'W-O', 'unitOfMeasure' => 'm3',
            'currentReading' => 5, 'billedReading' => 5, 'ratePerUnit' => 10, 'history' => [], 'prepaid' => false,
        ]));

        $this->artisan('pms:switch-meters-to-prepaid')->assertSuccessful();

        $rows = app(Tenancy::class)->withoutScope(fn () => Meter::query()->orderBy('id')->get());
        $this->assertTrue($rows->every(fn ($m) => $m->prepaid), 'both customers\' meters were switched');
        $this->assertSame(['org_b', 'org_test'], $rows->map(fn ($m) => $m->getRawOriginal('organizationId'))->sort()->values()->all());
        $this->assertSame(1, MeterCredit::query()->count(), 'this customer sees only its own ledger row');
    }

    // ---- The service itself refuses what it must, whoever calls it -----------------------------------------------------

    public function test_the_service_enforces_its_own_amount_method_and_reason_rules(): void
    {
        $this->meter();
        $service = app(MeterCreditService::class);
        $admin = $this->w->admin;
        $refused = function (callable $call) {
            try {
                $call();
            } catch (HttpException $e) {
                return $e->getStatusCode();
            }

            return null;
        };

        $this->assertSame(422, $refused(fn () => $service->topUp($admin, 'mtr_p', 0, 'cash')));
        $this->assertSame(422, $refused(fn () => $service->topUp($admin, 'mtr_p', -5, 'cash')));
        $this->assertSame(422, $refused(fn () => $service->topUp($admin, 'mtr_p', 10_000_001, 'cash')));
        $this->assertSame(422, $refused(fn () => $service->topUp($admin, 'mtr_p', 100, 'bitcoin')));
        $this->assertSame(422, $refused(fn () => $service->adjust($admin, 'mtr_p', 0, 'nothing')));
        $this->assertSame(422, $refused(fn () => $service->adjust($admin, 'mtr_p', 100, '   ')));
        $this->assertSame(422, $refused(fn () => $service->adjust($admin, 'mtr_p', 10_000_001, 'too big')));
        $this->assertSame(0, $this->balance());
        $this->assertSame(0, MeterCredit::query()->count());

        $service->topUp($admin, 'mtr_p', 10_000_000, 'cash');
        $this->assertSame(10_000_000, $this->balance());
    }

    public function test_the_service_will_not_credit_a_postpaid_meter_even_when_asked_directly(): void
    {
        $this->meter(['prepaid' => false]);
        $service = app(MeterCreditService::class);

        foreach ([fn () => $service->topUp($this->w->admin, 'mtr_p', 100, 'cash'), fn () => $service->adjust($this->w->admin, 'mtr_p', 100, 'x')] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        $this->assertSame(0, $this->balance());
    }

    public function test_a_postpaid_meter_is_never_billed_by_any_path_that_would_have_billed_a_prepaid_one_by_mistake(): void
    {
        // Each of these paths is guarded twice over; this checks the result from the outside, with real unbilled use on both kinds.
        $this->meter(['id' => 'mtr_pre', 'meterNumber' => 'PRE', 'billedReading' => 100, 'currentReading' => 250]);
        $this->meter(['id' => 'mtr_post', 'meterNumber' => 'POST', 'prepaid' => false, 'billedReading' => 100, 'currentReading' => 250, 'creditBalance' => 0]);

        app(UtilityBillingService::class)->run();
        $this->as($this->w->managerA)->postJson('/api/v1/meters/bill-all')->assertOk();

        $lines = Invoice::query()->get()->flatMap(fn ($i) => $i->lineItems)->pluck('meterId')->all();
        $this->assertSame(['mtr_post'], array_values(array_unique($lines)));
    }

    // ---- Postpaid billing leaves prepaid meters alone ------------------------------------------------------------------

    public function test_invoice_billing_never_bills_a_prepaid_meter_even_with_use_unbilled(): void
    {
        $this->meter(['billedReading' => 100, 'currentReading' => 250, 'creditBalance' => 500]);       // a marker left behind

        $this->assertSame(0, app(UtilityBillingService::class)->run()['invoices']);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/bill')->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/bill-all')->assertOk();
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/bill-preview', [])->assertOk()->assertJsonPath('data.ok', false);

        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(500, $this->balance());
    }

    public function test_a_prepaid_and_a_postpaid_meter_on_one_unit_are_billed_separately(): void
    {
        $this->meter(['billedReading' => 100, 'currentReading' => 250]);
        $this->meter(['id' => 'mtr_w', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3', 'prepaid' => false, 'billedReading' => 10, 'currentReading' => 20, 'ratePerUnit' => 100, 'history' => []]);

        $this->assertSame(1, app(UtilityBillingService::class)->run()['invoices']);

        $this->assertSame(1_000, Invoice::query()->sole()->total, 'only the water meter, 10 units × ₦100');
    }

    public function test_the_last_reading_at_move_out_comes_off_the_credit_and_no_final_invoice_is_raised_for_it(): void
    {
        $this->meter(['creditBalance' => 10_000]);

        $this->as($this->w->managerA)->postJson('/api/v1/leases/lease_a/terminate', ['closingReadings' => [['meterId' => 'mtr_p', 'value' => 130]]])->assertOk();

        $this->assertSame(10_000 - 1_800, $this->balance());                   // 30 units × ₦60
        $this->assertSame(0, Invoice::query()->count(), 'the setUp cleared the rent invoice, so nothing at all was raised');
    }
}

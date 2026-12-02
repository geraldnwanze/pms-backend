<?php

namespace Tests\Feature\Levies;

use App\Mail\RentReminderMail;
use App\Models\AuditLog;
use App\Models\DemandNotice;
use App\Models\Invoice;
use App\Models\LevyCharge;
use App\Models\Notification;
use App\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\PmsTestCase;

/** Levy arrears: who owes what per unit, a unit's statement, and the demand notices sent for what is overdue. Today is 20 Nov 2026. */
class LevyArrearsTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
        $this->charge('chg_sc', 'Service charge');
    }

    private function charge(string $id, string $name, string $property = 'prop_a'): LevyCharge
    {
        return LevyCharge::query()->create(['id' => $id, 'propertyId' => $property, 'name' => $name, 'basis' => 'flat', 'amount' => 1, 'cycle' => 'monthly', 'startDate' => '2026-01-01', 'active' => true]);
    }

    /** A levy invoice with the unit, payer, charge and dates the test cares about. */
    private function levy(string $due, int $total, int $paid = 0, array $over = []): Invoice
    {
        $unit = $over['unitId'] ?? 'unit_a';
        $property = $unit === 'unit_b' ? 'prop_b' : 'prop_a';
        $tenant = $over['tenantId'] ?? ($unit === 'unit_b' ? 'ten_bee' : 'ten_ada');
        $id = $over['id'] ?? 'inv_'.uniqid();

        return Invoice::query()->create($over + [
            'id' => $id, 'code' => 'INV-'.strtoupper(substr($id, -5)), 'kind' => 'levy', 'chargeId' => $property === 'prop_b' ? 'chg_b' : 'chg_sc',
            'leaseId' => null, 'unitId' => $unit, 'propertyId' => $property, 'tenantId' => $tenant,
            'issueDate' => '2026-01-01', 'dueDate' => $due, 'periodStart' => "{$due}/{$id}", 'periodEnd' => $due,      // unique per invoice, as the index demands
            'lineItems' => [['id' => 'li_1', 'description' => 'Service charge', 'type' => 'levy', 'amount' => $total]],
            'total' => $total, 'amountPaid' => $paid, 'status' => $paid >= $total ? 'fully-paid' : ($paid > 0 ? 'partially-paid' : 'unpaid'),
        ]);
    }

    private function report(array $query = [], $user = null)
    {
        return $this->as($user ?? $this->w->managerA)->getJson('/api/v1/levy-arrears?'.http_build_query($query));
    }

    // ---- The report ----------------------------------------------------

    public function test_a_unit_owing_levies_is_shown_with_what_is_owed_what_is_late_and_how_old(): void
    {
        $this->levy('2026-11-10', 100_000);                       // 10 days late
        $this->levy('2026-09-01', 50_000, 20_000);                // 80 days late, 30,000 left
        $this->levy('2026-12-01', 40_000);                        // not due yet

        $out = $this->report()->assertOk()->json('data');

        $this->assertCount(1, $out['units']);
        $row = $out['units'][0];
        $this->assertSame('UNIT_A', $row['unit']);
        $this->assertSame('Alpha Court', $row['property']);
        $this->assertSame('Ada Obi', $row['payer']);
        $this->assertSame(170_000, $row['outstanding']);
        $this->assertSame(130_000, $row['overdue']);
        $this->assertSame(80, $row['daysOverdue']);
        $this->assertSame('2026-09-01', $row['oldestDue']);
        $this->assertSame(3, $row['invoices']);
        $this->assertSame(['current' => 40_000, 'd1_30' => 100_000, 'd31_60' => 0, 'd61_90' => 30_000, 'd90plus' => 0], $row['ageing']);
    }

    public function test_the_summary_adds_up_billed_collected_owing_overdue_and_the_collection_rate_of_what_has_fallen_due(): void
    {
        $this->levy('2026-11-10', 100_000);
        $this->levy('2026-09-01', 50_000, 20_000);
        $this->levy('2026-12-01', 40_000, 10_000);                // paid ahead of its due date

        $s = $this->report()->json('data.summary');

        $this->assertSame(190_000, $s['billed']);
        $this->assertSame(30_000, $s['collected']);
        $this->assertSame(160_000, $s['outstanding']);
        $this->assertSame(130_000, $s['overdue']);
        $this->assertSame(13.3, $s['collectionRate'], '20,000 of the 150,000 that has fallen due: not of everything raised, and an advance payment does not count');
        $this->assertSame(1, $s['unitsOwing']);
        $this->assertSame(100_000, $s['ageing']['d1_30']);
    }

    public function test_there_is_no_collection_rate_before_anything_has_fallen_due(): void
    {
        $this->levy('2026-12-01', 40_000);

        $this->assertNull($this->report()->json('data.summary.collectionRate'));
    }

    public function test_the_ageing_buckets_break_at_30_60_and_90_days(): void
    {
        foreach ([['2026-11-20', 'current'], ['2026-11-19', 'd1_30'], ['2026-10-21', 'd1_30'], ['2026-10-20', 'd31_60'], ['2026-09-21', 'd31_60'], ['2026-09-20', 'd61_90'], ['2026-08-22', 'd61_90'], ['2026-08-21', 'd90plus']] as [$due, $bucket]) {
            Invoice::query()->delete();
            $this->levy($due, 1_000);

            $ageing = $this->report(['overdue' => 0])->json('data.summary.ageing');
            $this->assertSame(1_000, $ageing[$bucket], "due {$due} belongs in {$bucket}");
        }
    }

    public function test_settled_cancelled_and_rent_invoices_are_not_arrears(): void
    {
        $this->levy('2026-11-01', 10_000, 10_000);                                             // paid
        $this->levy('2026-11-01', 10_000, 0, ['status' => 'cancelled']);
        $this->w->invoice(['dueDate' => '2026-11-01']);                                        // rent
        $this->levy('2026-11-01', 7_000);

        $out = $this->report()->json('data');

        $this->assertSame(7_000, $out['summary']['outstanding']);
        $this->assertSame(7_000, $out['units'][0]['outstanding']);
        $this->assertSame(17_000, $out['summary']['billed'], 'cancelled and rent invoices are not counted as billed either');
    }

    public function test_a_late_fee_is_part_of_what_is_owed(): void
    {
        $this->levy('2026-11-01', 110_000, 0, ['penalty' => 10_000]);      // total already includes the fee

        $this->assertSame(110_000, $this->report()->json('data.units.0.outstanding'));
    }

    public function test_units_with_nothing_late_are_left_out_unless_everything_owed_is_asked_for(): void
    {
        $this->levy('2026-12-01', 40_000);

        $this->assertSame([], $this->report()->json('data.units'));
        $this->assertCount(1, $this->report(['overdue' => 0])->json('data.units'));
    }

    public function test_a_unit_whose_payer_changed_has_a_row_for_each_person(): void
    {
        $this->levy('2026-10-01', 10_000);
        $this->levy('2026-11-01', 20_000, 0, ['tenantId' => 'ten_bee']);

        $rows = collect($this->report()->json('data.units'));

        $this->assertEqualsCanonicalizing(['Ada Obi', 'Bee Okoro'], $rows->pluck('payer')->all());
    }

    public function test_the_worst_unit_comes_first(): void
    {
        $this->levy('2026-11-01', 10_000);
        $this->levy('2026-11-01', 90_000, 0, ['unitId' => 'unit_b']);

        $this->assertSame(['UNIT_B', 'UNIT_A'], collect($this->as($this->w->admin)->getJson('/api/v1/levy-arrears')->json('data.units'))->pluck('unit')->all());
    }

    public function test_it_can_be_narrowed_to_a_property_or_a_charge_and_breaks_down_by_charge(): void
    {
        $this->charge('chg_sec', 'Security');
        $this->charge('chg_b', 'Estate dues', 'prop_b');
        $this->levy('2026-11-01', 10_000);
        $this->levy('2026-11-01', 30_000, 0, ['chargeId' => 'chg_sec']);
        $this->levy('2026-11-01', 90_000, 0, ['unitId' => 'unit_b']);

        $all = $this->as($this->w->admin)->getJson('/api/v1/levy-arrears')->json('data');
        $this->assertSame(['Estate dues', 'Security', 'Service charge'], collect($all['byCharge'])->pluck('name')->all(), 'worst first');
        $this->assertSame(130_000, $all['summary']['outstanding']);

        $this->assertSame(40_000, $this->as($this->w->admin)->getJson('/api/v1/levy-arrears?propertyId=prop_a')->json('data.summary.outstanding'));
        $this->assertSame(30_000, $this->as($this->w->admin)->getJson('/api/v1/levy-arrears?chargeId=chg_sec')->json('data.summary.outstanding'));
    }

    public function test_each_person_sees_only_the_properties_they_belong_to_and_only_staff_see_arrears(): void
    {
        $this->levy('2026-11-01', 10_000);
        $this->levy('2026-11-01', 90_000, 0, ['unitId' => 'unit_b']);

        $this->assertSame(10_000, $this->report()->json('data.summary.outstanding'));                      // manager A
        $this->assertSame(10_000, $this->report([], $this->w->financeA)->json('data.summary.outstanding'));
        $this->assertSame(10_000, $this->report([], $this->w->ownerA)->json('data.summary.outstanding'));  // owners may look
        $this->assertSame(100_000, $this->report([], $this->w->admin)->json('data.summary.outstanding'));
        $this->report(['propertyId' => 'prop_b'])->assertForbidden();
        $this->report([], $this->w->tenantUser)->assertForbidden();
        $this->report([], $this->w->stranger)->assertForbidden();
    }

    // ---- The statement -------------------------------------------------

    public function test_a_units_statement_lists_its_invoices_payments_position_and_notices(): void
    {
        $a = $this->levy('2026-09-01', 50_000, 20_000, ['id' => 'inv_old']);
        $this->levy('2026-11-10', 100_000, 0, ['id' => 'inv_new']);
        $this->levy('2026-12-01', 40_000, 0, ['id' => 'inv_next']);
        Payment::query()->create(['id' => 'pay_1', 'invoiceId' => $a->id, 'unitId' => 'unit_a', 'propertyId' => 'prop_a', 'tenantId' => 'ten_ada', 'amount' => 20_000, 'method' => 'transfer', 'reference' => 'REF1', 'paymentDate' => '2026-09-05', 'status' => 'approved']);
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a']])->assertOk();

        $s = $this->as($this->w->managerA)->getJson('/api/v1/units/unit_a/levy-statement')->assertOk()->json('data');

        $this->assertSame('UNIT_A', $s['unit']['code']);
        $this->assertSame('Alpha Court', $s['unit']['property']);
        $this->assertSame('Ada Obi', $s['payer']['name']);
        $this->assertSame(['inv_old', 'inv_new', 'inv_next'], array_column($s['invoices'], 'id'), 'oldest first');
        $this->assertSame(0, $s['invoices'][2]['daysOverdue'], 'an invoice not yet due is not late, and never shows a negative number');
        $this->assertSame(['charge' => 'Service charge', 'owing' => 30_000, 'daysOverdue' => 80], array_intersect_key($s['invoices'][0], array_flip(['charge', 'owing', 'daysOverdue'])));
        $this->assertSame([['invoiceId' => 'inv_old', 'amount' => 20_000, 'reference' => 'REF1', 'status' => 'approved']], array_map(fn ($p) => array_intersect_key($p, array_flip(['invoiceId', 'amount', 'reference', 'status'])), $s['payments']));
        $this->assertSame(['billed' => 190_000, 'paid' => 20_000, 'owing' => 170_000, 'overdue' => 130_000], $s['totals']);
        $this->assertSame(30_000, $s['ageing']['d61_90']);
        $this->assertSame(40_000, $s['ageing']['current']);
        $this->assertCount(1, $s['notices']);
        $this->assertSame(130_000, $s['notices'][0]['amount']);
    }

    public function test_a_statement_is_refused_for_a_property_the_person_is_not_on_and_to_non_staff(): void
    {
        $this->as($this->w->managerA)->getJson('/api/v1/units/unit_b/levy-statement')->assertForbidden();
        $this->as($this->w->tenantUser)->getJson('/api/v1/units/unit_a/levy-statement')->assertForbidden();
        $this->as($this->w->managerA)->getJson('/api/v1/units/nope/levy-statement')->assertNotFound();
        $this->as($this->w->admin)->getJson('/api/v1/units/unit_b/levy-statement')->assertOk();
    }

    // ---- Demand notices ------------------------------------------------

    public function test_a_demand_notice_covers_only_what_is_overdue_tells_the_payer_and_is_recorded(): void
    {
        $this->levy('2026-11-01', 100_000, 0, ['id' => 'inv_late']);
        $this->levy('2026-12-01', 40_000, 0, ['id' => 'inv_soon']);              // not due yet: not demanded

        $out = $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a'], 'note' => 'Please clear by Friday.'])->assertOk()->json('data');

        $this->assertSame(1, $out['issued']);
        $notice = DemandNotice::query()->sole();
        $this->assertSame(100_000, $notice->amount);
        $this->assertSame(['inv_late'], $notice->invoiceIds);
        $this->assertSame('2026-11-01', $notice->oldestDueDate);
        $this->assertSame('ten_ada', $notice->payerId);
        $this->assertSame('2026-11-20', $notice->issuedOn);
        $this->assertSame($this->w->managerA->id, $notice->issuedById);
        $this->assertSame('Please clear by Friday.', $notice->note);
        $this->assertStringStartsWith('DN-', $notice->code);

        $told = Notification::query()->where('forUserId', 'ten_ada')->where('title', 'like', 'Demand notice%')->sole();
        $this->assertStringContainsString('₦100,000 is overdue on 1 invoice', $told->body);
        $this->assertSame('/portal/bills/inv_late', $told->link);
        $this->assertSame(1, AuditLog::query()->where('entity', 'DemandNotice')->where('entityId', $notice->id)->count());
    }

    public function test_a_unit_with_nothing_overdue_or_out_of_reach_is_skipped_and_said_so_without_revealing_anything(): void
    {
        $this->levy('2026-12-01', 40_000);                                                   // not due
        $this->levy('2026-11-01', 90_000, 0, ['unitId' => 'unit_b']);                        // another property's

        $out = $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a', 'unit_b', 'unit_ghost']])->assertOk()->json('data');

        $this->assertSame(0, $out['issued']);
        $reasons = collect($out['results'])->pluck('reason', 'unitId');
        $this->assertSame('nothing overdue', $reasons['unit_a']);
        $this->assertSame('not found', $reasons['unit_b'], 'a unit on a property the manager is not on looks the same as one that does not exist');
        $this->assertSame('not found', $reasons['unit_ghost']);
        $this->assertSame(0, DemandNotice::query()->count());
    }

    public function test_a_unit_is_not_pestered_twice_in_a_week_unless_asked_to_be(): void
    {
        $this->levy('2026-11-01', 100_000);
        $send = fn (array $extra = []) => $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a']] + $extra)->json('data');

        $this->assertSame(1, $send()['issued']);
        $second = $send();
        $this->assertSame(0, $second['issued']);
        $this->assertSame('already sent this week', $second['results'][0]['reason']);

        $this->assertSame(1, $send(['force' => true])['issued']);
        $this->assertSame(2, DemandNotice::query()->count());

        Carbon::setTestNow('2026-11-28 09:00:00');                                           // a week and a day later
        $this->assertSame(1, $send()['issued']);
    }

    public function test_each_person_owing_on_a_unit_gets_their_own_notice(): void
    {
        $this->levy('2026-10-01', 10_000);
        $this->levy('2026-11-01', 20_000, 0, ['tenantId' => 'ten_bee']);

        $out = $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a']])->json('data');

        $this->assertSame(2, $out['issued']);
        $this->assertEqualsCanonicalizing([10_000, 20_000], DemandNotice::query()->pluck('amount')->all());
        $this->assertSame(1, Notification::query()->where('forUserId', 'ten_ada')->where('title', 'like', 'Demand notice%')->count());
        $this->assertSame(1, Notification::query()->where('forUserId', 'ten_bee')->where('title', 'like', 'Demand notice%')->count());
    }

    public function test_only_those_who_manage_charges_can_send_notices(): void
    {
        $this->levy('2026-11-01', 100_000);
        $post = fn ($user) => $this->as($user)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a'], 'force' => true]);

        $post($this->w->ownerA)->assertForbidden();
        $post($this->w->tenantUser)->assertForbidden();
        $post($this->w->stranger)->assertForbidden();
        $post($this->w->financeA)->assertOk();
        $post($this->w->managerA)->assertOk();
        $post($this->w->admin)->assertOk();
    }

    public function test_the_request_must_name_units(): void
    {
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', [])->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => []])->assertStatus(422);
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a'], 'note' => str_repeat('x', 501)])->assertStatus(422);
    }

    public function test_the_notice_history_is_scoped_to_the_properties_the_person_is_on(): void
    {
        $this->charge('chg_b', 'Estate dues', 'prop_b');
        $this->levy('2026-11-01', 100_000);
        $this->levy('2026-11-01', 50_000, 0, ['unitId' => 'unit_b']);
        $this->as($this->w->admin)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a', 'unit_b']])->assertOk();

        $mine = $this->as($this->w->managerA)->getJson('/api/v1/demand-notices')->assertOk()->json('data');
        $this->assertSame(['UNIT_A'], array_column($mine, 'unit'));
        $this->assertSame('Ada Obi', $mine[0]['payer']);
        $this->assertSame(1, $mine[0]['invoices']);

        $this->assertCount(2, $this->as($this->w->admin)->getJson('/api/v1/demand-notices')->json('data'));
        $this->as($this->w->managerA)->getJson('/api/v1/demand-notices?propertyId=prop_b')->assertForbidden();
        $this->as($this->w->tenantUser)->getJson('/api/v1/demand-notices')->assertForbidden();
    }

    public function test_the_report_shows_when_a_unit_was_last_sent_a_notice_and_how_many(): void
    {
        $this->levy('2026-11-01', 100_000);
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a']]);
        $this->as($this->w->managerA)->postJson('/api/v1/demand-notices', ['unitIds' => ['unit_a'], 'force' => true]);

        $row = $this->report()->json('data.units.0');

        $this->assertSame('2026-11-20', $row['lastNotice']);
        $this->assertSame(2, $row['notices']);
    }

    // ---- Reminders say what they are about -----------------------------

    public function test_an_overdue_reminder_for_a_levy_names_the_charge_and_one_for_rent_still_says_rent(): void
    {
        $this->w->invoice(['id' => 'inv_rent', 'dueDate' => '2026-11-10']);
        $this->levy('2026-11-10', 100_000, 0, ['id' => 'inv_levy']);

        $this->as($this->w->managerA)->postJson('/api/v1/reminders/overdue')->assertOk();

        $titles = Notification::query()->where('forUserId', 'ten_ada')->pluck('title')->all();
        $this->assertContains('Rent overdue', $titles);
        $this->assertContains('Service charge overdue', $titles);
        Mail::assertQueued(RentReminderMail::class, fn (RentReminderMail $m) => $m->build()->hasSubject('Service charge overdue: invoice INV-_LEVY'));
        Mail::assertQueued(RentReminderMail::class, fn (RentReminderMail $m) => $m->build()->hasSubject('Rent overdue: invoice INV-_RENT'));
    }

    public function test_the_daily_command_words_a_levy_reminder_the_same_way(): void
    {
        $this->levy('2026-11-25', 100_000, 0, ['id' => 'inv_soon1']);                        // due in 5 days

        $this->artisan('pms:rent-reminders')->assertSuccessful();

        $this->assertSame(1, Notification::query()->where('forUserId', 'ten_ada')->where('title', 'Service charge due soon')->count());
        Mail::assertQueued(RentReminderMail::class, function (RentReminderMail $m) {
            $m->assertSeeInHtml('Your service charge is due soon');

            return $m->hasSubject('Service charge due soon: invoice INV-SOON1');
        });
    }
}

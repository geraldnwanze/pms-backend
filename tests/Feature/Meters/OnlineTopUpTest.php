<?php

namespace Tests\Feature\Meters;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\Meter;
use App\Models\MeterCredit;
use App\Models\Notification;
use App\Models\Payment;
use App\Services\MeterCreditService;
use App\Services\MetricsService;
use App\Services\PaystackService;
use App\Support\Modules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\PmsTestCase;
use Tests\Support\FakePaystack;
use Tests\Support\World;

/** Topping up a prepaid meter online: a Paystack payment with no invoice that credits the meter once Paystack confirms it. Today is 20 Nov 2026. */
class OnlineTopUpTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
        $this->meter();
    }

    private function meter(array $over = []): Meter
    {
        return Meter::query()->create($over + [
            'id' => 'mtr_p', 'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'electricity', 'meterNumber' => 'E-100', 'unitOfMeasure' => 'kWh',
            'currentReading' => 100, 'billedReading' => 100, 'ratePerUnit' => 60, 'history' => [['date' => '2026-11-01', 'value' => 100]], 'prepaid' => true, 'creditBalance' => 0,
        ]);
    }

    private function start(int $amount = 6_000, string $meterId = 'mtr_p', $as = null)
    {
        return $this->as($as ?? $this->w->tenantUser)->postJson('/api/v1/payments/paystack/top-up', ['meterId' => $meterId, 'amount' => $amount]);
    }

    /** Start a checkout as the tenant and return the payment row. */
    private function checkout(int $amount = 6_000): Payment
    {
        return Payment::query()->findOrFail($this->start($amount)->assertOk()->json('data.payment.id'));
    }

    private function paid(Payment $p, int $naira): void
    {
        $this->paystack->transaction($p->gatewayReference, FakePaystack::cardTransaction($p->gatewayReference, $naira * 100));
    }

    private function verify(Payment $p, $as = null)
    {
        return $this->as($as ?? $this->w->tenantUser)->postJson('/api/v1/payments/paystack/verify', ['reference' => $p->gatewayReference]);
    }

    private function webhook(Payment $p)
    {
        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $p->gatewayReference]]);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, World::paystackSecret('org_test'))];

        return $this->call('POST', '/api/v1/webhooks/paystack/'.World::paystackToken('org_test'), [], [], [], $headers, $body);
    }

    private function balance(): int
    {
        return (int) Meter::query()->find('mtr_p')->creditBalance;
    }

    // ---- Starting a checkout -------------------------------------------------------------------------------------------

    public function test_the_tenant_starts_a_checkout_that_is_a_payment_for_the_meter_and_not_for_an_invoice(): void
    {
        $r = $this->start(6_000)->assertOk()->json('data');

        $this->assertStringStartsWith('https://checkout.paystack.test/PSK-', $r['authorizationUrl']);
        $p = Payment::query()->sole();
        $this->assertSame($r['reference'], $p->gatewayReference);
        $this->assertSame('meter-topup', $p->type);
        $this->assertSame('initiated', $p->status);
        $this->assertSame('online', $p->method);
        $this->assertSame(6_000, $p->amount);
        $this->assertSame('mtr_p', $p->meterId);
        $this->assertNull($p->invoiceId);
        $this->assertSame('ten_ada', $p->tenantId);
        $this->assertSame('lease_a', $p->leaseId);
        $this->assertSame('unit_a', $p->unitId);
        $this->assertSame('prop_a', $p->propertyId);
        $this->assertSame('paystack', $p->gateway);
        $this->assertSame(0, $this->balance(), 'nothing is credited until Paystack confirms');
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_paystack_is_asked_for_the_amount_in_kobo_with_the_meter_in_its_metadata_and_a_way_back(): void
    {
        $this->start(6_000)->assertOk();

        $call = $this->paystack->to('transaction/initialize')[0];
        $this->assertSame(600_000, $call['data']['amount']);
        $this->assertSame('NGN', $call['data']['currency']);
        $this->assertSame('ada@tenant.test', $call['data']['email']);
        $this->assertSame('mtr_p', $call['data']['metadata']['meterId']);
        $this->assertSame('E-100', $call['data']['metadata']['meterNumber']);
        $this->assertStringContainsString('/portal/pay/callback', $call['data']['callback_url']);
        $this->assertSame('Bearer '.World::paystackSecret('org_test'), $call['auth'], 'the customer\'s own Paystack account, never the platform\'s');
    }

    public function test_the_amount_must_be_a_whole_number_within_the_limits(): void
    {
        foreach ([99, 0, -100, 10_000_001, 150.5, 'lots', null] as $bad) {
            $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/top-up', ['meterId' => 'mtr_p', 'amount' => $bad])->assertStatus(422);
        }
        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/top-up', ['amount' => 500])->assertStatus(422);
        $this->assertSame(0, Payment::query()->count());

        $this->start(100)->assertOk();
        $this->start(10_000_000)->assertOk();
    }

    public function test_only_the_tenant_who_holds_the_unit_can_top_up_its_meter(): void
    {
        $this->meter(['id' => 'mtr_b', 'propertyId' => 'prop_b', 'unitId' => 'unit_b', 'meterNumber' => 'E-B']);

        $this->start(1_000, 'mtr_b')->assertStatus(403);                                  // another unit's meter
        $this->start(1_000, 'mtr_p', $this->w->managerA)->assertStatus(403);              // staff credit by hand instead
        $this->start(1_000, 'mtr_p', $this->w->stranger)->assertStatus(403);
        $this->start(1_000, 'mtr_p', $this->w->admin)->assertStatus(403);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_tenant_whose_lease_has_ended_cannot_top_up_the_unit_they_left(): void
    {
        Lease::query()->whereKey('lease_a')->update(['status' => 'terminated']);

        $this->start()->assertStatus(403);
    }

    public function test_there_must_be_a_prepaid_meter_with_a_rate(): void
    {
        $this->start(1_000, 'nope')->assertStatus(404);

        Meter::query()->whereKey('mtr_p')->update(['prepaid' => false]);
        $this->start()->assertStatus(404);

        Meter::query()->whereKey('mtr_p')->update(['prepaid' => true, 'ratePerUnit' => 0]);
        $this->start()->assertStatus(422);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_online_payments_must_be_connected_and_utilities_switched_on(): void
    {
        $this->w->organization->forceFill(['paystackSecretKey' => null])->save();
        $this->start()->assertStatus(503);

        $this->w->organization->forceFill(['paystackSecretKey' => World::paystackSecret('org_test')])->save();
        app(Modules::class)->set('utilities', false);
        $this->start()->assertStatus(403)->assertJsonPath('module', 'utilities');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_checkout_paystack_will_not_start_is_recorded_as_failed_and_credits_nothing(): void
    {
        $this->paystack->initializeAccepted = false;

        $this->start()->assertStatus(502)->assertJsonPath('message', 'We could not start the payment. Please try again in a moment.');

        $this->assertSame('failed', Payment::query()->sole()->status);
        $this->assertSame(0, $this->balance());
    }

    public function test_when_paystack_cannot_be_reached_the_payment_is_marked_failed_not_left_open(): void
    {
        $this->paystack->unreachable = true;

        $this->start()->assertStatus(502);

        $p = Payment::query()->sole();
        $this->assertSame('failed', $p->status);
        $this->assertSame('Could not reach Paystack.', $p->rejectionReason);
        $this->assertSame(0, $this->balance());
    }

    // ---- Confirming it -------------------------------------------------------------------------------------------------

    public function test_when_paystack_confirms_the_payment_the_meter_is_credited_and_the_tenant_told(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);

        $r = $this->verify($p)->assertOk()->json('data');

        $this->assertSame('approved', $r['status']);
        $this->assertSame(6_000, $this->balance());
        $row = MeterCredit::query()->sole();
        $this->assertSame('topup', $row->kind);
        $this->assertSame(6_000, $row->amount);
        $this->assertSame(6_000, $row->balanceAfter);
        $this->assertSame('online', $row->method);
        $this->assertSame($p->id, $row->paymentId);
        $this->assertSame($p->gatewayReference, $row->reference);
        $this->assertSame('ten_ada', $row->tenantId);
        $this->assertSame('approved', $p->fresh()->status);
        $this->assertSame(6_000, $p->fresh()->balanceAfter);

        $told = Notification::query()->where('forUserId', 'ten_ada')->where('title', 'Credit added')->sole();
        $this->assertStringContainsString('₦6,000', $told->body);
        $this->assertSame('/portal/utilities?meter=mtr_p', $told->link);
        $this->assertSame(1, AuditLog::query()->where('summary', 'like', "Online top-up {$p->code} credited ₦6,000 to meter E-100")->count());
    }

    public function test_the_credit_then_buys_units_and_is_used_by_readings_like_any_other(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $this->verify($p)->assertOk();

        $this->assertEquals(100.0, Meter::query()->find('mtr_p')->remainingUnits);
        $this->as($this->w->managerA)->postJson('/api/v1/meters/mtr_p/readings', ['value' => 110, 'date' => '2026-11-20'])->assertCreated();

        $this->assertSame(5_400, $this->balance());
    }

    public function test_the_webhook_credits_the_meter_without_the_tenant_coming_back(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);

        $this->webhook($p)->assertOk();

        $this->assertSame(6_000, $this->balance());
        $this->assertSame('approved', $p->fresh()->status);
    }

    public function test_the_webhook_and_the_return_together_credit_it_once(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);

        $this->webhook($p)->assertOk();
        $this->verify($p)->assertOk();
        $this->webhook($p)->assertOk();
        $this->verify($p)->assertOk();

        $this->assertSame(6_000, $this->balance());
        $this->assertSame(1, MeterCredit::query()->where('kind', 'topup')->count());
        $this->assertSame(1, Notification::query()->where('title', 'Credit added')->count());
    }

    public function test_the_database_itself_refuses_a_second_credit_for_one_payment(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $this->verify($p)->assertOk();

        $this->expectException(UniqueConstraintViolationException::class);
        MeterCredit::query()->create(['id' => 'mcr_dupe', 'meterId' => 'mtr_p', 'kind' => 'topup', 'amount' => 6_000, 'paymentId' => $p->id]);
    }

    public function test_only_what_paystack_says_was_paid_is_credited(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 4_000);                                              // asked for ₦6,000, ₦4,000 came in

        $this->verify($p)->assertOk();

        $this->assertSame(4_000, $this->balance());
        $this->assertSame(4_000, $p->fresh()->amount);
    }

    public function test_a_payment_that_was_not_completed_credits_nothing(): void
    {
        $failed = $this->checkout(1_000);
        $this->paystack->transaction($failed->gatewayReference, ['status' => 'failed', 'gateway_response' => 'Declined', 'amount' => 100_000]);
        $abandoned = $this->checkout(2_000);
        $this->paystack->transaction($abandoned->gatewayReference, ['status' => 'abandoned', 'gateway_response' => 'Abandoned', 'amount' => 200_000]);
        $unpaid = $this->checkout(3_000);
        $this->paystack->transaction($unpaid->gatewayReference, ['status' => 'ongoing', 'amount' => 300_000]);

        $this->assertSame('failed', $this->verify($failed)->assertOk()->json('data.status'));
        $this->assertSame('failed', $this->verify($abandoned)->assertOk()->json('data.status'));
        $this->assertSame('initiated', $this->verify($unpaid)->assertOk()->json('data.status'));

        $this->assertSame(0, $this->balance());
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_a_payment_for_a_meter_that_can_no_longer_take_credit_is_not_lost_or_half_done(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        Meter::query()->whereKey('mtr_p')->delete();                         // gone before Paystack confirmed

        $this->verify($p)->assertStatus(422);

        $this->assertSame('initiated', $p->fresh()->status, 'left as it was, for a person to sort out with the reference');
        $this->assertSame(0, MeterCredit::query()->count());
    }

    public function test_a_top_up_after_an_overdrawn_meter_pays_the_debt_first(): void
    {
        Meter::query()->whereKey('mtr_p')->update(['creditBalance' => -300]);
        $p = $this->checkout(1_000);
        $this->paid($p, 1_000);

        $this->verify($p)->assertOk();

        $this->assertSame(700, $this->balance());
    }

    // ---- Two things at once, and the service on its own ---------------------------------------------------------------

    public function test_a_second_settler_holding_a_stale_copy_credits_nothing_more(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $stale = Payment::query()->find($p->id);                          // read while it was still 'initiated'

        $this->verify($p)->assertOk();                                    // the return gets there first
        $done = app(MeterCreditService::class)->creditFromPayment($stale);   // the webhook arrives holding the old copy

        $this->assertSame('approved', $done->status);
        $this->assertSame(6_000, $this->balance());
        $this->assertSame(1, MeterCredit::query()->where('kind', 'topup')->count());
    }

    public function test_the_payment_is_read_under_a_row_lock_before_it_is_credited(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has no row locks (it lets one writer in at a time); this is checked on Postgres.');
        }

        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = strtolower($q->sql);
        });

        $this->verify($p)->assertOk();

        $this->assertNotEmpty(array_filter($queries, fn ($sql) => str_contains($sql, '"payments"') && str_contains($sql, 'for update')), 'the payment must be selected FOR UPDATE');
        $this->assertNotEmpty(array_filter($queries, fn ($sql) => str_contains($sql, '"meters"') && str_contains($sql, 'for update')), 'and so must the meter');
    }

    public function test_the_service_enforces_the_limits_itself_whoever_calls_it(): void
    {
        $service = app(PaystackService::class);
        $codeOf = function (int $amount) use ($service) {
            try {
                $service->initializeTopUp($this->w->tenantUser, 'mtr_p', $amount);
            } catch (HttpException $e) {
                return $e->getStatusCode();
            }

            return null;
        };

        $this->assertSame(422, $codeOf(99));
        $this->assertSame(422, $codeOf(0));
        $this->assertSame(422, $codeOf(10_000_001));
        $this->assertSame(0, Payment::query()->count());
        $this->assertNull($codeOf(100));
        $this->assertNull($codeOf(10_000_000));
    }

    public function test_a_lease_that_has_run_out_or_not_yet_begun_does_not_hold_the_unit(): void
    {
        Lease::query()->whereKey('lease_a')->update(['endDate' => '2026-11-19']);        // ended yesterday, still marked active
        $this->start()->assertStatus(403);

        Lease::query()->whereKey('lease_a')->update(['startDate' => '2026-11-21', 'endDate' => '2027-11-20']);   // starts tomorrow
        $this->start()->assertStatus(403);

        Lease::query()->whereKey('lease_a')->update(['startDate' => '2026-11-20']);      // starts today
        $this->start()->assertOk();
    }

    public function test_the_payment_remembers_which_meter_it_is_for(): void
    {
        $p = $this->checkout(6_000);

        $this->assertSame('mtr_p', $p->meterId);
        $this->assertNull($p->invoiceId);
    }

    // ---- Where it shows, and what it is not ----------------------------------------------------------------------------

    public function test_a_top_up_is_not_counted_as_rent_collected(): void
    {
        $this->w->invoice(['id' => 'inv_rent', 'total' => 100_000, 'amountPaid' => 100_000, 'status' => 'fully-paid']);
        Payment::query()->create(['id' => 'pay_rent', 'invoiceId' => 'inv_rent', 'propertyId' => 'prop_a', 'tenantId' => 'ten_ada', 'type' => 'rent', 'amount' => 100_000, 'paymentDate' => '2026-11-10', 'status' => 'approved']);
        Payment::query()->create(['id' => 'pay_untyped', 'propertyId' => 'prop_a', 'tenantId' => 'ten_ada', 'amount' => 5_000, 'paymentDate' => '2026-11-11', 'status' => 'approved']);
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $this->verify($p)->assertOk();

        $statement = app(MetricsService::class)->ownerStatement($this->w->ownerA->id, '2026-11-01', '2026-11-30');

        $this->assertSame(105_000, $statement['grossCollections'], 'the ₦6,000 of meter credit is not rent; a payment with no type still counts');
    }

    public function test_an_online_top_up_cannot_be_refunded_as_a_payment(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $this->verify($p)->assertOk();

        $this->as($this->w->financeA)->postJson("/api/v1/payments/{$p->id}/refund", ['reason' => 'changed my mind'])->assertStatus(422);

        $this->assertSame('approved', $p->fresh()->status);
        $this->assertSame(6_000, $this->balance());
    }

    public function test_the_payment_shows_to_the_tenant_and_the_staff_of_the_property_and_to_nobody_else(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $this->verify($p)->assertOk();

        $ids = fn ($who) => $this->as($who)->getJson('/api/v1/payments')->assertOk()->json('data.*.id');

        $this->assertContains($p->id, $ids($this->w->tenantUser));
        $this->assertContains($p->id, $ids($this->w->managerA));
        $this->assertContains($p->id, $ids($this->w->financeA));
        $this->assertNotContains($p->id, $ids($this->w->ownerB));
    }

    public function test_a_top_up_cannot_be_forged_through_the_manual_payment_form(): void
    {
        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/submit', [
            'invoiceId' => $this->w->invoice->id ?? 'x', 'type' => 'meter-topup', 'method' => 'cash', 'amount' => 5_000, 'paymentDate' => '2026-11-20', 'reference' => 'FORGED',
        ])->assertStatus(422);

        $this->assertSame(0, MeterCredit::query()->count());
        $this->assertSame(0, $this->balance());
    }

    public function test_another_tenants_reference_credits_nothing_to_this_meter(): void
    {
        $p = $this->checkout(6_000);
        $this->paid($p, 6_000);
        $other = Meter::query()->create(['id' => 'mtr_o', 'propertyId' => 'prop_a', 'unitId' => 'unit_a', 'type' => 'water', 'meterNumber' => 'W-1', 'unitOfMeasure' => 'm3', 'currentReading' => 1, 'billedReading' => 1, 'ratePerUnit' => 10, 'history' => [], 'prepaid' => true, 'creditBalance' => 0]);

        $this->verify($p)->assertOk();

        $this->assertSame(0, (int) $other->fresh()->creditBalance);
        $this->assertSame(6_000, $this->balance());
    }
}

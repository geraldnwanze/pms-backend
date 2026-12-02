<?php

namespace Tests\Feature\Plans;

use App\Models\BillingCharge;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\Unit;
use App\Models\User;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\PmsTestCase;
use Tests\Support\FakePaystack;
use Tests\Support\World;

/** Monthly card subscriptions: the checkout, the daily charge, retries, restriction, suspension and the way back. */
class SubscriptionTest extends PmsTestCase
{
    private User $super;

    private Tenancy $tenancy;

    protected function setUp(): void
    {
        parent::setUp();

        World::freezeAt('2026-12-01 10:00:00');
        $this->tenancy = app(Tenancy::class);
        $this->super = World::user('superadmin', 'boss@pms.test');
        // As a new customer is: on a trial, not yet paying.
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'paidUntil' => null, 'trialEndsAt' => now()->addDays(14)->toIso8601String()])->save();
    }

    private function org(): Organization
    {
        return Organization::query()->findOrFail('org_test');
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->super)->json($method, "/api/v1/{$uri}", $data);
    }

    /** The reference of a started checkout. */
    private function subscribe(string $plan = 'growth'): string
    {
        return $this->api('POST', 'billing/subscribe', ['plan' => $plan])->assertOk()->json('data.reference');
    }

    /** Paystack says this checkout was paid (with a reusable card). */
    private function paid(string $reference, int $naira, array $auth = []): void
    {
        $this->paystack->transaction($reference, FakePaystack::cardTransaction($reference, $naira * 100, $auth));
    }

    /** Subscribe and pay the first month, as the customer would. */
    private function activate(string $plan = 'growth'): Subscription
    {
        $reference = $this->subscribe($plan);
        $this->paid($reference, (int) config("plans.plans.{$plan}.price"));
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();

        return Subscription::query()->where('status', 'active')->firstOrFail();
    }

    private function bill(): void
    {
        $this->artisan('pms:bill-subscriptions')->assertSuccessful();
    }

    private function at(string $when): void
    {
        World::freezeAt($when);
    }

    private function titles(): array
    {
        return Notification::query()->where('kind', 'system')->orderBy('createdAt')->pluck('title')->all();
    }

    private function chargeCalls(): int
    {
        return count($this->paystack->to('/transaction/charge_authorization'));
    }

    // ---- starting a subscription ----------------------------------------------------------------------------------

    public function test_subscribing_starts_a_card_only_checkout_for_the_first_month_and_changes_nothing_yet(): void
    {
        $res = $this->api('POST', 'billing/subscribe', ['plan' => 'growth'])->assertOk();

        $this->assertStringStartsWith('https://checkout.paystack.test/SBN-', $res->json('data.authorizationUrl'));
        $call = $this->paystack->to('/transaction/initialize')[0]['data'];
        $this->assertSame(30_000 * 100, $call['amount']);
        $this->assertSame(['card'], $call['channels']);
        $this->assertSame('boss@pms.test', $call['email']);
        $this->assertStringEndsWith('/billing/callback', $call['callback_url']);
        $this->assertSame(['purpose' => 'subscription', 'organizationId' => 'org_test', 'subscriptionId' => Subscription::query()->value('id')], $call['metadata']);

        $charge = BillingCharge::query()->firstOrFail();
        $this->assertSame(['subscribe', 'growth', 30_000, 'initiated'], [$charge->kind, $charge->plan, $charge->amount, $charge->status]);
        $this->assertSame('trialing', $this->org()->planState(), 'nothing changes until it is paid');
        $this->assertNull(Subscription::query()->where('status', 'active')->first());
    }

    public function test_only_the_superadmin_handles_billing(): void
    {
        $this->activate();
        $calls = [['POST', 'billing/subscribe', ['plan' => 'starter']], ['POST', 'billing/card', []], ['POST', 'billing/verify', ['reference' => 'SBN-X']],
            ['POST', 'billing/cancel', []], ['POST', 'billing/resume', []], ['PUT', 'billing/plan', ['plan' => 'scale']]];

        foreach (['admin', 'ownerA', 'managerA', 'financeA', 'tenantUser'] as $who) {
            foreach ($calls as [$method, $uri, $data]) {
                $this->api($method, $uri, $data, $this->w->{$who})->assertForbidden();
            }
        }
        $this->assertSame('growth', $this->org()->plan);
    }

    public function test_a_plan_that_cannot_be_bought_or_does_not_fit_is_refused(): void
    {
        $this->api('POST', 'billing/subscribe', ['plan' => 'enterprise'])->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->api('POST', 'billing/subscribe', ['plan' => 'platinum'])->assertStatus(422)->assertJsonValidationErrors('plan');

        foreach (range(1, 10) as $i) {
            Unit::query()->create(['id' => "u_{$i}", 'code' => "U{$i}", 'status' => 'available']);   // 12 units; Starter holds 10
        }
        $this->api('POST', 'billing/subscribe', ['plan' => 'starter'])->assertStatus(422)->assertJsonPath('errors.plan.0', 'You have 12 units, more than Starter allows (10). Remove some or choose a larger plan.');
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_it_says_so_when_paystack_is_not_set_up(): void
    {
        config(['services.paystack.secret_key' => null]);

        $this->api('POST', 'billing/subscribe', ['plan' => 'growth'])->assertStatus(503);
        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_a_checkout_that_paystack_will_not_start_leaves_nothing_behind(): void
    {
        $this->paystack->initializeAccepted = false;

        $this->api('POST', 'billing/subscribe', ['plan' => 'growth'])->assertStatus(502);

        $this->assertSame([], Subscription::query()->whereIn('status', ['active', 'pending'])->pluck('id')->all());
        $this->assertSame('failed', BillingCharge::query()->value('status'));
    }

    // ---- finishing the checkout --------------------------------------------------------------------------------

    public function test_paying_activates_the_plan_for_a_month_and_keeps_the_card_not_the_number(): void
    {
        $sub = $this->activate('growth');
        $org = $this->org();

        $this->assertSame(['growth', 'subscribed', null], [$org->plan, $org->planState(), $org->trialEndsAt]);
        $this->assertNotNull($org->subscribedAt);
        $this->assertSame('2027-01-01', Carbon::parse($org->paidUntil)->toDateString());
        $this->assertSame(['active', 'visa', '4081', '2027-01-01'], [$sub->status, $sub->cardBrand, $sub->last4, Carbon::parse($sub->currentPeriodEnd)->toDateString()]);

        $charge = BillingCharge::query()->firstOrFail();
        $this->assertSame(['success', 30_000], [$charge->status, $charge->amount]);
        $this->assertContains('Payment received', $this->titles());
    }

    public function test_the_card_token_is_encrypted_at_rest_and_never_in_any_response(): void
    {
        $this->activate();

        $this->assertNotSame('AUTH_secret123', DB::table('subscriptions')->value('authorizationCode'));
        $this->assertSame('AUTH_secret123', Subscription::query()->firstOrFail()->authorizationCode);

        foreach (['billing', 'bootstrap'] as $uri) {
            $body = $this->api('GET', $uri)->assertOk()->getContent();
            $this->assertStringNotContainsString('AUTH_secret123', $body, $uri);
            $this->assertStringNotContainsString('authorizationCode', $body, $uri);
        }
    }

    public function test_confirming_twice_does_not_pay_twice(): void
    {
        $reference = $this->subscribe();
        $this->paid($reference, 30_000);

        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();
        $end = $this->org()->paidUntil;
        $this->at('2026-12-05 10:00:00');
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();

        $this->assertSame($end, $this->org()->paidUntil);
        $this->assertSame(1, BillingCharge::query()->where('status', 'success')->count());
    }

    public function test_an_amount_that_is_not_what_was_asked_for_is_not_accepted(): void
    {
        $reference = $this->subscribe('growth');
        $this->paid($reference, 10_000);                                  // someone paid Starter's price for Growth

        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk()->assertJsonPath('data.result.status', 'failed');

        $this->assertSame('trialing', $this->org()->planState());
        $this->assertSame('failed', BillingCharge::query()->value('status'));
    }

    public function test_an_abandoned_checkout_changes_nothing_and_an_unknown_one_waits(): void
    {
        $abandoned = $this->subscribe();
        $this->paystack->transaction($abandoned, ['status' => 'abandoned', 'reference' => $abandoned, 'amount' => 30_000 * 100]);
        $this->api('POST', 'billing/verify', ['reference' => $abandoned])->assertOk()->assertJsonPath('data.result.status', 'failed');
        $this->assertSame('failed', BillingCharge::query()->where('reference', $abandoned)->value('status'));

        $unknown = $this->subscribe();                                    // Paystack does not know it (yet)
        $this->api('POST', 'billing/verify', ['reference' => $unknown])->assertOk()->assertJsonPath('data.result.status', 'pending');
        $this->assertSame('initiated', BillingCharge::query()->where('reference', $unknown)->value('status'));
        $this->assertSame('trialing', $this->org()->planState());
    }

    public function test_the_webhook_finishes_a_payment_even_if_the_customer_never_came_back(): void
    {
        $reference = $this->subscribe();
        $this->paid($reference, 30_000);

        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);
        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_secret')], $body)->assertOk();

        $this->assertSame('subscribed', $this->org()->planState());
    }

    public function test_a_card_that_cannot_be_charged_again_still_buys_the_month_but_has_no_card_on_file(): void
    {
        $reference = $this->subscribe();
        $this->paid($reference, 30_000, ['reusable' => false]);
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();

        $this->assertSame('subscribed', $this->org()->planState());
        $this->assertNull(Subscription::query()->value('last4'));
        $this->assertNull($this->api('GET', 'billing')->json('data.current.subscription.card'));
    }

    public function test_someone_elses_payment_reference_is_nothing_to_us(): void
    {
        $other = World::organization('org_other', 'Other Estates');
        $theirs = $this->tenancy->run($other, function () {
            $sub = Subscription::query()->create(['id' => 'sub_theirs', 'plan' => 'growth', 'status' => 'pending', 'email' => 'x@other.test', 'createdAt' => now()->toIso8601String()]);

            return BillingCharge::query()->create(['id' => 'chg_theirs', 'subscriptionId' => $sub->id, 'reference' => 'SBN-THEIRS', 'kind' => 'subscribe', 'plan' => 'growth', 'amount' => 30_000, 'status' => 'initiated', 'createdAt' => now()->toIso8601String()]);
        });
        $this->paid('SBN-THEIRS', 30_000);

        $this->api('POST', 'billing/verify', ['reference' => 'SBN-THEIRS'])->assertNotFound();
        $this->api('POST', 'billing/verify', ['reference' => 'PSK-RENT'])->assertNotFound();
        $this->assertSame('initiated', $this->tenancy->withoutScope(fn () => BillingCharge::query()->find($theirs->id))->status);
    }

    public function test_a_second_subscription_is_refused_and_so_is_one_on_a_custom_arrangement(): void
    {
        $this->activate();
        $this->api('POST', 'billing/subscribe', ['plan' => 'scale'])->assertStatus(409)->assertJsonPath('message', 'You already have a subscription. Change your plan instead.');

        $this->org()->forceFill(['subscribedAt' => now()->toIso8601String(), 'plan' => 'enterprise', 'paidUntil' => null])->save();
        Subscription::query()->delete();
        $this->api('POST', 'billing/subscribe', ['plan' => 'starter'])->assertStatus(409)->assertJsonPath('message', 'Your account is on a custom arrangement. Contact support to change it.');
    }

    public function test_subscribing_after_the_trial_ended_lets_the_account_add_units_again(): void
    {
        $this->org()->forceFill(['trialEndsAt' => now()->subDay()->toIso8601String()])->save();
        $this->assertSame('expired', $this->org()->planState());
        $unit = ['propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => 'NEW', 'type' => '1-Bedroom', 'status' => 'available', 'rent' => 1];
        $this->api('POST', 'units', $unit)->assertStatus(402);

        $this->activate();

        $this->api('POST', 'units', $unit)->assertCreated();
    }

    // ---- the monthly charge --------------------------------------------------------------------------------------

    public function test_nothing_is_charged_before_the_month_is_up(): void
    {
        $this->activate();
        $this->at('2026-12-31 23:00:00');

        $this->bill();

        $this->assertSame(0, $this->chargeCalls());
    }

    public function test_when_the_month_is_up_the_saved_card_is_charged_the_plans_price_and_the_next_month_follows_on(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');                                   // the run came a day after the period ended

        $this->bill();

        $call = $this->paystack->to('/transaction/charge_authorization')[0]['data'];
        $this->assertSame([30_000 * 100, 'AUTH_secret123', 'boss@pms.test'], [$call['amount'], $call['authorization_code'], $call['email']]);
        $this->assertMatchesRegularExpression('/^SBN-sub_[a-z0-9]+-20270101-1$/', $call['reference']);

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['active', 0, '2027-01-01', '2027-02-01'], [$sub->status, $sub->failedAttempts, Carbon::parse($sub->currentPeriodStart)->toDateString(), Carbon::parse($sub->currentPeriodEnd)->toDateString()]);
        $this->assertSame('2027-02-01', Carbon::parse($this->org()->paidUntil)->toDateString(), 'the anniversary is kept');
        $this->assertSame(2, BillingCharge::query()->where('status', 'success')->count());
    }

    public function test_the_card_is_charged_on_the_due_date_itself_even_in_the_morning_before_the_hour_the_period_began(): void
    {
        $this->activate();                                                   // paid at 10:00; the month ends 1 Jan at 10:00
        $this->at('2027-01-01 05:30:00');

        $this->bill();

        $this->assertSame(1, $this->chargeCalls());
        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['2027-01-01T10:00:00+00:00', '2027-02-01T10:00:00+00:00'], [Carbon::parse($sub->currentPeriodStart)->toIso8601String(), Carbon::parse($sub->currentPeriodEnd)->toIso8601String()]);
    }

    public function test_the_card_token_is_not_part_of_the_models_own_output_either(): void
    {
        $this->activate();
        $sub = Subscription::query()->firstOrFail();

        $this->assertArrayNotHasKey('authorizationCode', $sub->toArray());
        $this->assertStringNotContainsString('AUTH_secret123', $sub->toJson());
    }

    public function test_only_the_superadmin_can_complete_a_payment_even_when_called_straight_at_the_service(): void
    {
        $reference = $this->subscribe();
        $this->paid($reference, 30_000);

        try {
            app(SubscriptionService::class)->complete($reference, $this->w->financeA);
            $this->fail('expected a refusal');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('initiated', BillingCharge::query()->where('reference', $reference)->value('status'));
    }

    public function test_running_it_again_the_same_day_charges_nobody_twice(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');

        $this->bill();
        $this->bill();
        $this->bill();

        $this->assertSame(1, $this->chargeCalls());
    }

    public function test_a_declined_card_makes_the_account_past_due_tells_the_owner_and_keeps_everything_working(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('declined');

        $this->bill();

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['past_due', 1, '2027-01-02'], [$sub->status, $sub->failedAttempts, Carbon::parse($sub->nextAttemptAt)->toDateString()]);
        $this->assertSame('past_due', $this->org()->planState());
        $this->assertContains('Your subscription payment failed', $this->titles());
        $this->assertSame('failed', BillingCharge::query()->where('kind', 'renewal')->value('status'));

        $unit = ['propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => 'STILL', 'type' => '1-Bedroom', 'status' => 'available', 'rent' => 1];
        $this->api('POST', 'units', $unit)->assertCreated();               // inside the grace window nothing is taken away
    }

    public function test_the_failed_charge_is_retried_on_the_schedule_and_paying_late_starts_a_fresh_month(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('declined', 'declined');
        $this->bill();                                                      // attempt 1 fails; next on the 2nd

        $this->at('2027-01-03 05:30:00');
        $this->bill();                                                      // the retry day has come: fails again (attempt 2)
        $this->assertSame(2, Subscription::query()->value('failedAttempts'));

        $this->at('2027-01-04 05:30:00');
        $this->bill();                                                      // next retry is the 4th: the card works now

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['active', 0, null], [$sub->status, $sub->failedAttempts, $sub->nextAttemptAt]);
        $this->assertSame('2027-01-04', Carbon::parse($sub->currentPeriodStart)->toDateString(), 'late payment starts the month today');
        $this->assertSame('subscribed', $this->org()->planState());
        $this->assertSame(3, $this->chargeCalls());
    }

    public function test_the_retries_stop_after_the_last_one_and_the_charge_is_not_attempted_every_day(): void
    {
        $this->activate();
        $this->paystack->defaultCharge = 'declined';

        foreach (['2027-01-02', '2027-01-03', '2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08', '2027-01-09'] as $day) {
            $this->at("{$day} 05:30:00");
            $this->bill();
        }

        // Attempts: the due date (1 Jan 10:00 → the 2nd), then +1, +3, +5 days; and nothing between or after.
        $this->assertSame(4, $this->chargeCalls());
        $this->assertNull(Subscription::query()->value('nextAttemptAt'));
    }

    public function test_a_week_late_the_account_cannot_add_units_but_everything_else_still_works(): void
    {
        $this->activate();
        $this->paystack->defaultCharge = 'declined';
        $this->at('2027-01-02 05:30:00');
        $this->bill();

        $this->at('2027-01-08 11:00:00');                                  // 7 days after the period ended
        $this->assertSame('lapsed', $this->org()->planState());
        $unit = ['propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => 'LATE', 'type' => '1-Bedroom', 'status' => 'available', 'rent' => 1];
        $this->api('POST', 'units', $unit)->assertStatus(402)->assertJsonPath('message', 'Your subscription payment is overdue. Update your card to add more units.');
        $this->api('GET', 'units')->assertOk();
        $this->as($this->w->financeA)->getJson('/api/v1/payments')->assertOk();
    }

    public function test_two_weeks_late_the_account_is_suspended_and_only_its_superadmin_can_get_in_to_pay(): void
    {
        $this->activate();
        $this->paystack->defaultCharge = 'declined';
        foreach (['2027-01-02', '2027-01-03', '2027-01-04', '2027-01-06'] as $day) {
            $this->at("{$day} 05:30:00");
            $this->bill();
        }
        $this->assertSame('active', $this->org()->status, 'not yet');

        $this->at('2027-01-15 05:30:00');                                  // 14 days after the period ended
        $this->bill();

        $org = $this->org();
        $this->assertSame(['suspended', 'non-payment'], [$org->status, $org->suspendedReason]);

        // Everyone else is locked out, with a reason.
        $this->api('GET', 'bootstrap', [], $this->w->tenantUser)->assertStatus(403)->assertJsonPath('errors.account.0', 'suspended');
        $this->api('GET', 'properties', [], $this->w->ownerA)->assertStatus(403);
        // The superadmin can reach billing and sign out, and nothing else.
        $this->api('GET', 'billing')->assertOk()->assertJsonPath('data.current.suspended', true);
        $this->api('GET', 'auth/me')->assertOk();
        $this->api('GET', 'bootstrap')->assertStatus(402)->assertJsonPath('errors.account.0', 'suspended-for-non-payment');
        $this->api('GET', 'properties')->assertStatus(402);
    }

    public function test_the_superadmin_of_a_suspended_account_can_sign_in_but_nobody_else_can(): void
    {
        $this->org()->forceFill(['status' => 'suspended', 'suspendedReason' => 'non-payment'])->save();

        $this->postJson('/api/v1/auth/login', ['email' => $this->super->email, 'password' => 'password'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $this->w->admin->email, 'password' => 'password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => $this->w->tenantUser->email, 'password' => 'password'])->assertStatus(422);
    }

    public function test_an_account_suspended_for_any_other_reason_stays_shut_to_its_superadmin_too(): void
    {
        $this->org()->forceFill(['status' => 'suspended', 'suspendedReason' => null])->save();

        $this->postJson('/api/v1/auth/login', ['email' => $this->super->email, 'password' => 'password'])->assertStatus(422);
        $this->api('GET', 'billing')->assertStatus(403);
    }

    public function test_replacing_the_card_pays_the_overdue_month_and_brings_a_suspended_account_back(): void
    {
        $this->activate();
        $this->paystack->defaultCharge = 'declined';
        foreach (['2027-01-02', '2027-01-03', '2027-01-04', '2027-01-06'] as $day) {
            $this->at("{$day} 05:30:00");
            $this->bill();
        }
        $this->at('2027-01-15 05:30:00');
        $this->bill();
        $this->assertSame('suspended', $this->org()->status);

        // The customer signs in, starts a card change, enters a new card at Paystack and comes back.
        $reference = $this->api('POST', 'billing/card')->assertOk()->json('data.reference');
        $this->assertSame(50 * 100, $this->paystack->to('/transaction/initialize')[count($this->paystack->to('/transaction/initialize')) - 1]['data']['amount']);
        $this->paystack->transaction($reference, FakePaystack::cardTransaction($reference, 50 * 100, ['authorization_code' => 'AUTH_new999', 'last4' => '1111', 'brand' => 'mastercard', 'signature' => 'SIG_new']));
        $this->paystack->defaultCharge = 'success';                       // the new card works
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk()->assertJsonPath('data.result.status', 'approved');

        $org = $this->org();
        $this->assertSame(['active', null, 'subscribed'], [$org->status, $org->suspendedReason, $org->planState()]);
        $sub = Subscription::query()->where('status', 'active')->firstOrFail();
        $this->assertSame(['mastercard', '1111', 'AUTH_new999', 0], [$sub->cardBrand, $sub->last4, $sub->authorizationCode, $sub->failedAttempts]);
        $this->assertCount(1, $this->paystack->to('/refund'), 'the card check was refunded');
        $this->assertCount(1, $this->paystack->to('/customer/deactivate_authorization'), 'the old card was switched off');
        $this->assertContains('Your account is active again', $this->titles());
        $this->api('GET', 'bootstrap', [], $this->w->tenantUser)->assertOk();                  // everyone is back
    }

    public function test_a_replacement_card_that_cannot_be_charged_again_is_refused_and_the_old_one_stays(): void
    {
        $this->activate();
        $reference = $this->api('POST', 'billing/card')->assertOk()->json('data.reference');
        $this->paystack->transaction($reference, FakePaystack::cardTransaction($reference, 50 * 100, ['reusable' => false, 'authorization_code' => 'AUTH_once', 'last4' => '0000']));

        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk()->assertJsonPath('data.result.status', 'failed');

        $this->assertSame(['AUTH_secret123', '4081'], [Subscription::query()->value('authorizationCode'), Subscription::query()->value('last4')]);
    }

    public function test_when_paystack_cannot_be_reached_nothing_is_counted_against_the_customer_and_nobody_is_charged_twice(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('timeout');

        $this->bill();

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['active', 0], [$sub->status, $sub->failedAttempts], 'not a failure: the charge may have gone through');
        $this->assertSame('pending', BillingCharge::query()->where('kind', 'renewal')->value('status'));
        $this->assertNotContains('Your subscription payment failed', $this->titles());

        // Paystack had in fact taken the money. The next run asks instead of charging again.
        $reference = BillingCharge::query()->where('kind', 'renewal')->value('reference');
        $this->paid($reference, 30_000);
        $this->at('2027-01-03 05:30:00');
        $this->bill();

        $this->assertSame(1, $this->chargeCalls(), 'no second charge');
        $this->assertSame('success', BillingCharge::query()->where('reference', $reference)->value('status'));
        $this->assertSame('subscribed', $this->org()->planState());
    }

    public function test_running_the_job_again_soon_after_a_timeout_asks_instead_of_charging_again(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('timeout');
        $this->bill();                                                      // the request got no answer; Paystack does not know it

        $this->at('2027-01-02 11:00:00');                                  // later the same day
        $this->bill();

        $this->assertSame(1, $this->chargeCalls(), 'the same reference is never sent twice while it might still be in flight');
        $this->assertSame('pending', BillingCharge::query()->where('kind', 'renewal')->value('status'));
    }

    public function test_a_charge_that_never_reached_paystack_is_counted_as_failed_after_a_day_and_billing_carries_on(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('timeout');                                // sent, no answer, and Paystack never saw it
        $this->bill();

        $this->at('2027-01-03 06:00:00');                                  // a day on: still nothing at Paystack
        $this->bill();

        $first = BillingCharge::query()->where('kind', 'renewal')->orderBy('createdAt')->first();
        $this->assertSame(['failed', 'The payment never reached Paystack.'], [$first->status, $first->message]);
        $this->assertSame(2, $this->chargeCalls(), 'and the customer was charged afresh, once');
        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['active', 0], [$sub->status, $sub->failedAttempts], 'the second try went through');
        $this->assertContains('Your subscription payment failed', $this->titles());
    }

    public function test_a_charge_that_never_arrives_and_keeps_failing_ends_in_suspension_not_in_limbo(): void
    {
        $this->activate();
        $this->paystack->defaultCharge = 'timeout';

        foreach (['2027-01-02', '2027-01-04', '2027-01-06', '2027-01-08', '2027-01-10', '2027-01-12', '2027-01-14', '2027-01-16'] as $day) {
            $this->at("{$day} 05:30:00");
            $this->bill();
        }

        $this->assertSame('suspended', $this->org()->status, 'unconfirmed charges are not a way to stay unbilled and unsuspended');
    }

    public function test_an_unconfirmed_charge_that_turns_out_to_have_failed_counts_as_a_failure(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('timeout');
        $this->bill();
        $reference = BillingCharge::query()->where('kind', 'renewal')->value('reference');
        $this->paystack->transaction($reference, ['status' => 'failed', 'reference' => $reference, 'amount' => 30_000 * 100, 'gateway_response' => 'Insufficient Funds']);

        $this->paystack->defaultCharge = 'declined';                        // and the retry that follows is declined too
        $this->at('2027-01-03 05:30:00');
        $this->bill();

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['past_due', 2], [$sub->status, $sub->failedAttempts], 'the unconfirmed charge counted once, the retry again');
        $this->assertSame('failed', BillingCharge::query()->where('reference', $reference)->value('status'));
        $this->assertContains('Your subscription payment failed', $this->titles());
    }

    public function test_a_subscription_with_no_card_on_file_fails_clearly_when_it_falls_due(): void
    {
        $reference = $this->subscribe();
        $this->paid($reference, 30_000, ['reusable' => false]);
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();
        $this->at('2027-01-02 05:30:00');

        $this->bill();

        $this->assertSame(0, $this->chargeCalls());
        $this->assertSame('past_due', Subscription::query()->value('status'));
        $this->assertSame('There is no card on file that can be charged.', BillingCharge::query()->where('kind', 'renewal')->value('message'));
    }

    // ---- cancelling ---------------------------------------------------------------------------------------------

    public function test_cancelling_keeps_the_plan_until_the_paid_month_ends_and_then_stops_for_good(): void
    {
        $this->activate();
        $this->api('POST', 'billing/cancel')->assertOk();

        $this->at('2026-12-20 10:00:00');
        $this->bill();
        $this->assertSame('subscribed', $this->org()->planState(), 'the month is paid for');
        $this->assertSame(0, $this->chargeCalls());

        $this->at('2027-01-02 05:30:00');
        $this->bill();

        $this->assertSame(0, $this->chargeCalls(), 'never charged again');
        $this->assertSame('cancelled', Subscription::query()->latest('createdAt')->value('status'));
        $this->assertSame('expired', $this->org()->planState());
        $this->assertContains('Your subscription has ended', $this->titles());
        $unit = ['propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => 'AFTER', 'type' => '1-Bedroom', 'status' => 'available', 'rent' => 1];
        $this->api('POST', 'units', $unit)->assertStatus(402)->assertJsonPath('message', 'Your subscription has ended. Subscribe to add more units.');
        $this->api('GET', 'units')->assertOk();                             // what they have is still theirs
    }

    public function test_changing_your_mind_before_the_month_ends_keeps_the_subscription_going(): void
    {
        $this->activate();
        $this->api('POST', 'billing/cancel')->assertOk();
        $this->api('POST', 'billing/resume')->assertOk();

        $this->at('2027-01-02 05:30:00');
        $this->bill();

        $this->assertSame(1, $this->chargeCalls());
        $this->assertSame('subscribed', $this->org()->planState());
    }

    public function test_there_is_nothing_to_cancel_or_resume_without_a_subscription(): void
    {
        $this->api('POST', 'billing/cancel')->assertStatus(409);
        $this->api('POST', 'billing/resume')->assertStatus(409);
        $this->activate();
        $this->api('POST', 'billing/resume')->assertStatus(409);
    }

    // ---- changing plan --------------------------------------------------------------------------------------------

    public function test_a_bigger_plan_is_charged_in_full_now_and_starts_a_new_month(): void
    {
        $this->activate('starter');
        $this->at('2026-12-10 10:00:00');

        $res = $this->api('PUT', 'billing/plan', ['plan' => 'scale'])->assertOk();

        $this->assertSame('upgraded', $res->json('meta.change.change'));
        $call = $this->paystack->to('/transaction/charge_authorization')[0]['data'];
        $this->assertSame(80_000 * 100, $call['amount']);
        $sub = Subscription::query()->where('status', 'active')->firstOrFail();
        $this->assertSame(['scale', '2026-12-10', '2027-01-10'], [$sub->plan, Carbon::parse($sub->currentPeriodStart)->toDateString(), Carbon::parse($sub->currentPeriodEnd)->toDateString()]);
        $this->assertSame(['scale', 200], [$this->org()->plan, $res->json('data.current.units.limit')]);
    }

    public function test_an_upgrade_the_card_declines_changes_nothing(): void
    {
        $this->activate('starter');
        $this->paystack->charges('declined');

        $this->api('PUT', 'billing/plan', ['plan' => 'growth'])->assertStatus(422)->assertJsonPath('errors.plan.0', 'Insufficient Funds Your plan has not changed.');

        $this->assertSame('starter', $this->org()->plan);
        $this->assertSame('failed', BillingCharge::query()->where('kind', 'upgrade')->value('status'));
    }

    public function test_an_upgrade_whose_answer_never_arrives_is_settled_later_without_a_second_charge(): void
    {
        $this->activate('starter');
        $this->paystack->charges('timeout');

        $this->api('PUT', 'billing/plan', ['plan' => 'growth'])->assertStatus(502);
        $this->assertSame('starter', $this->org()->plan);
        $reference = BillingCharge::query()->where('kind', 'upgrade')->value('reference');

        $this->paid($reference, 30_000);                                    // it had gone through
        $this->at('2026-12-02 05:30:00');
        $this->bill();

        $this->assertSame(1, $this->chargeCalls());
        $this->assertSame('growth', $this->org()->plan);
    }

    public function test_a_smaller_plan_waits_for_the_next_renewal_and_is_charged_the_smaller_price_then(): void
    {
        $this->activate('growth');

        $res = $this->api('PUT', 'billing/plan', ['plan' => 'starter'])->assertOk();

        $this->assertSame('scheduled', $res->json('meta.change.change'));
        $this->assertSame(['growth', 'starter'], [$this->org()->plan, Subscription::query()->value('pendingPlan')], 'still on Growth until the month is up');
        $this->assertSame(0, $this->chargeCalls());

        $this->at('2027-01-02 05:30:00');
        $this->bill();

        $this->assertSame(10_000 * 100, $this->paystack->to('/transaction/charge_authorization')[0]['data']['amount']);
        $this->assertSame(['starter', null], [$this->org()->plan, Subscription::query()->value('pendingPlan')]);
    }

    public function test_a_scheduled_downgrade_is_dropped_if_the_units_no_longer_fit_by_then(): void
    {
        $this->activate('growth');
        $this->api('PUT', 'billing/plan', ['plan' => 'starter'])->assertOk();
        foreach (range(1, 12) as $i) {
            Unit::query()->create(['id' => "later_{$i}", 'code' => "L{$i}", 'status' => 'available']);   // 14 units now
        }
        $this->at('2027-01-02 05:30:00');

        $this->bill();

        $this->assertSame(30_000 * 100, $this->paystack->to('/transaction/charge_authorization')[0]['data']['amount'], 'charged for the plan they stay on');
        $this->assertSame(['growth', null], [$this->org()->plan, Subscription::query()->value('pendingPlan')]);
        $this->assertContains('Plan change not applied', $this->titles());
    }

    public function test_a_downgrade_that_does_not_fit_now_is_refused_and_a_scheduled_one_can_be_withdrawn(): void
    {
        $this->activate('scale');
        foreach (range(1, 20) as $i) {
            Unit::query()->create(['id' => "many_{$i}", 'code' => "M{$i}", 'status' => 'available']);   // 22 units
        }
        $this->api('PUT', 'billing/plan', ['plan' => 'starter'])->assertStatus(422)->assertJsonValidationErrors('plan');

        $this->api('PUT', 'billing/plan', ['plan' => 'growth'])->assertOk();
        $this->assertSame('growth', Subscription::query()->value('pendingPlan'));
        $this->api('PUT', 'billing/plan', ['plan' => 'scale'])->assertOk();                  // back to the plan they are on
        $this->assertNull(Subscription::query()->value('pendingPlan'));
    }

    public function test_choosing_the_plan_you_are_already_on_is_not_a_change(): void
    {
        $this->activate('growth');

        $this->api('PUT', 'billing/plan', ['plan' => 'growth'])->assertStatus(422);
        $this->assertSame(0, $this->chargeCalls());
    }

    public function test_after_the_trial_a_plan_can_only_be_bought_not_chosen(): void
    {
        $this->org()->forceFill(['trialEndsAt' => now()->subDay()->toIso8601String()])->save();

        $this->api('PUT', 'billing/plan', ['plan' => 'starter'])->assertStatus(402)->assertJsonPath('message', 'Subscribe to choose a plan.');
    }

    // ---- what the screens see ---------------------------------------------------------------------------------

    public function test_the_plan_summary_tells_the_app_what_it_may_do(): void
    {
        $trial = $this->api('GET', 'billing')->json('data.current');
        $this->assertSame([true, false, true, false], [$trial['canSubscribe'], $trial['canChange'], $trial['billingAvailable'], $trial['suspended']]);
        $this->assertNull($trial['subscription']);

        $this->activate('growth');
        $this->api('PUT', 'billing/plan', ['plan' => 'starter'])->assertOk();
        $paying = $this->api('GET', 'billing')->json('data.current');

        $this->assertSame([false, true, 'active', 'growth', 'starter', 30_000, 'Visa •••• 4081'], [
            $paying['canSubscribe'], $paying['canChange'], $paying['subscription']['status'], $paying['subscription']['plan'], $paying['subscription']['pendingPlan'],
            $paying['subscription']['amount'], $paying['subscription']['card']['label'],
        ]);
        $this->assertSame('2027-01-01', Carbon::parse($paying['subscription']['nextChargeAt'])->toDateString());
    }

    public function test_the_summary_counts_the_days_late_and_says_when_things_will_happen(): void
    {
        $this->activate();
        $this->at('2027-01-05 10:00:00');                                  // 4 days after 1 Jan 10:00
        $this->paystack->defaultCharge = 'declined';
        $this->bill();

        $s = $this->api('GET', 'billing')->json('data.current');

        $this->assertSame(['past_due', 4, '2027-01-08', '2027-01-15'], [$s['state'], $s['daysOverdue'], $s['restrictsOn'], $s['suspendsOn']]);
    }

    public function test_the_billing_history_lists_each_payment_newest_first(): void
    {
        $this->activate();
        $this->at('2027-01-02 05:30:00');
        $this->bill();

        $charges = $this->api('GET', 'billing')->json('data.charges');

        $this->assertSame(['renewal', 'subscribe'], collect($charges)->pluck('kind')->all());
        $this->assertSame([30_000, 'success'], [$charges[0]['amount'], $charges[0]['status']]);
    }

    public function test_the_plan_state_moves_through_the_grace_window_on_the_days_the_config_says(): void
    {
        $org = $this->org();
        $org->forceFill(['plan' => 'growth', 'subscribedAt' => '2026-01-01T00:00:00+00:00', 'paidUntil' => '2026-12-01T00:00:00+00:00'])->save();

        $this->at('2026-11-30 12:00:00');
        $this->assertSame('subscribed', $org->fresh()->planState());
        $this->at('2026-12-01 12:00:00');                                  // 0 whole days late
        $this->assertSame('past_due', $org->fresh()->planState());
        $this->at('2026-12-07 23:00:00');                                  // 6 days
        $this->assertSame('past_due', $org->fresh()->planState());
        $this->at('2026-12-08 01:00:00');                                  // 7 days
        $this->assertSame('lapsed', $org->fresh()->planState());

        config(['plans.billing.restrict_after_days' => 3]);
        $this->at('2026-12-04 01:00:00');
        $this->assertSame('lapsed', $org->fresh()->planState());
    }

    // ---- many customers --------------------------------------------------------------------------------------------

    public function test_each_customer_is_charged_its_own_card_and_price_and_one_failing_does_not_stop_the_rest(): void
    {
        $this->activate('growth');
        $other = World::organization('org_two', 'Two Estates');
        $twoSuper = $this->tenancy->run($other, fn () => World::user('superadmin', 'chief@two.test'));
        $this->tenancy->run($other, function () use ($other, $twoSuper) {
            $other->forceFill(['plan' => 'starter', 'subscribedAt' => now()->toIso8601String(), 'paidUntil' => now()->addMonth()->toIso8601String()])->save();
            Subscription::query()->create(['id' => 'sub_two', 'plan' => 'starter', 'status' => 'active', 'email' => $twoSuper->email, 'authorizationCode' => 'AUTH_two', 'last4' => '2222', 'cardBrand' => 'verve',
                'currentPeriodStart' => now()->toIso8601String(), 'currentPeriodEnd' => now()->addMonth()->toIso8601String(), 'startedAt' => now()->toIso8601String(), 'createdAt' => now()->toIso8601String(), 'cancelAtPeriodEnd' => false, 'failedAttempts' => 0]);
        });

        $this->at('2027-01-02 05:30:00');
        $this->paystack->charges('declined');                                                // the first customer charged is declined
        $this->bill();

        $charged = collect($this->paystack->to('/transaction/charge_authorization'))->pluck('data.amount', 'data.authorization_code')->all();
        $this->assertSame(['AUTH_secret123' => 3_000_000, 'AUTH_two' => 1_000_000], $charged, 'Growth ₦30,000 and Starter ₦10,000, each to its own card');
        $this->assertSame('past_due', Subscription::query()->value('status'));
        $this->assertSame('active', $this->tenancy->run($other, fn () => Subscription::query()->value('status')));
        $this->assertSame(['Payment received'], $this->tenancy->run($other, fn () => Notification::query()->where('kind', 'system')->pluck('title')->all()), 'and each is told only about its own');
    }

    public function test_a_failure_for_one_customer_is_reported_and_the_run_carries_on(): void
    {
        $this->activate();
        $other = World::organization('org_three', 'Three Estates');
        $this->tenancy->run($other, function () use ($other) {
            $other->forceFill(['plan' => 'growth', 'subscribedAt' => now()->toIso8601String()])->save();
            // An unreadable card token: this customer's run will blow up.
            DB::table('subscriptions')->insert(['id' => 'sub_bad', 'organizationId' => $other->id, 'plan' => 'growth', 'status' => 'active', 'email' => 'x@three.test', 'authorizationCode' => 'not-encrypted',
                'currentPeriodStart' => now()->toIso8601String(), 'currentPeriodEnd' => now()->subDay()->toIso8601String(), 'startedAt' => now()->subMonth()->toIso8601String(), 'createdAt' => now()->toIso8601String(), 'cancelAtPeriodEnd' => 0, 'failedAttempts' => 0]);
        });
        $this->at('2027-01-02 05:30:00');

        $this->artisan('pms:bill-subscriptions')->expectsOutputToContain('Three Estates')->assertSuccessful();

        $this->assertSame(1, $this->chargeCalls(), 'the healthy customer was still charged');
    }

    public function test_suspended_customers_are_still_looked_at_by_the_daily_run(): void
    {
        $this->activate();
        $this->org()->forceFill(['status' => 'suspended', 'suspendedReason' => 'non-payment'])->save();
        $this->paystack->defaultCharge = 'success';
        $this->at('2027-01-02 05:30:00');

        $this->bill();

        $this->assertSame(1, $this->chargeCalls());
        $this->assertSame('active', $this->org()->status, 'paying brings it back');
    }

    public function test_a_billing_payment_for_one_customer_never_touches_another(): void
    {
        $other = World::organization('org_four', 'Four Estates');
        $this->tenancy->run($other, function () use ($other) {
            $other->forceFill(['plan' => 'growth', 'trialEndsAt' => now()->addDays(3)->toIso8601String(), 'subscribedAt' => null])->save();
        });
        $reference = $this->subscribe();
        $this->paid($reference, 30_000);
        $this->api('POST', 'billing/verify', ['reference' => $reference])->assertOk();

        $this->assertSame('trialing', $other->fresh()->planState());
        $this->assertNull($other->fresh()->paidUntil);
    }

    public function test_the_summary_reads_the_stored_organization_not_a_stale_copy(): void
    {
        $this->activate();
        $service = app(PlanService::class);
        $this->assertSame('subscribed', $service->summary()['state']);

        Organization::query()->whereKey('org_test')->update(['paidUntil' => now()->subDays(2)->toIso8601String()]);

        $this->assertSame('past_due', $service->summary()['state']);
    }
}

<?php

namespace Tests\Feature\Payments;

use App\Models\AuditLog;
use App\Models\AutoDebitMandate;
use App\Models\BillingCharge;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PaystackService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\PmsTestCase;
use Tests\Support\FakePaystack;
use Tests\Support\World;

/** Each customer collects rent into its own Paystack account: its keys are connected, checked, kept encrypted, and used for its rent only. */
class PaystackKeysTest extends PmsTestCase
{
    private const NEW_SECRET = 'sk_test_brandnewsecret99';

    private const NEW_PUBLIC = 'pk_test_brandnewpublic99';

    private User $super;

    private Tenancy $tenancy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenancy = app(Tenancy::class);
        $this->super = World::user('superadmin', 'boss@pms.test');
    }

    private function org(): Organization
    {
        return Organization::query()->findOrFail('org_test');
    }

    private function connect(string $public = self::NEW_PUBLIC, string $secret = self::NEW_SECRET, ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->super)->putJson('/api/v1/integrations/paystack', ['publicKey' => $public, 'secretKey' => $secret]);
    }

    private function hook(string $reference, string $token, string $secret, array $event = []): TestResponse
    {
        $body = json_encode(($event ?: ['event' => 'charge.success']) + ['data' => ['reference' => $reference]]);

        return $this->call('POST', '/api/v1/webhooks/paystack/'.$token, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, $secret)], $body);
    }

    private function platformHook(string $reference, string $secret = 'sk_test_secret'): TestResponse
    {
        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);

        return $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, $secret)], $body);
    }

    /** A rent checkout the tenant has started and Paystack has marked paid. */
    private function paidCheckout(): Payment
    {
        $id = $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id])->assertOk()->json('data.payment.id');
        $payment = Payment::query()->findOrFail($id);
        $this->paystack->transaction($payment->gatewayReference, FakePaystack::cardTransaction($payment->gatewayReference, 100_000 * 100));

        return $payment;
    }

    private function authsUsed(): array
    {
        return array_values(array_unique(array_filter(array_column($this->paystack->calls, 'auth'))));
    }

    // ---- connecting ---------------------------------------------------------------------------------------------

    public function test_the_superadmin_connects_an_account_and_the_screen_never_gets_the_secret(): void
    {
        $res = $this->connect()->assertOk();

        $this->assertTrue($res->json('data.connected'));
        $this->assertSame(['test', self::NEW_PUBLIC, 'sk_test_••••et99'], [$res->json('data.mode'), $res->json('data.publicKey'), $res->json('data.secretHint')]);
        $token = $this->org()->paystackWebhookToken;
        $this->assertSame(40, strlen($token));
        $this->assertSame(url('/api/v1/webhooks/paystack/'.$token), $res->json('data.webhookUrl'));
        $this->assertStringNotContainsString(self::NEW_SECRET, $res->getContent());
        $this->assertNotNull($res->json('data.connectedAt'));
    }

    public function test_the_key_is_checked_with_paystack_using_the_key_itself_before_it_is_kept(): void
    {
        $this->connect()->assertOk();

        $check = $this->paystack->to('/balance');
        $this->assertCount(1, $check);
        $this->assertSame('Bearer '.self::NEW_SECRET, $check[0]['auth']);
    }

    public function test_the_secret_is_encrypted_at_rest_and_hidden_from_the_model(): void
    {
        $this->connect()->assertOk();

        $this->assertNotSame(self::NEW_SECRET, DB::table('organizations')->where('id', 'org_test')->value('paystackSecretKey'));
        $this->assertStringNotContainsString('brandnewsecret', (string) DB::table('organizations')->where('id', 'org_test')->value('paystackSecretKey'));
        $this->assertSame(self::NEW_SECRET, $this->org()->paystackSecretKey);
        $this->assertArrayNotHasKey('paystackSecretKey', $this->org()->toArray());
        $this->assertStringNotContainsString(self::NEW_SECRET, $this->org()->toJson());
    }

    public function test_a_live_pair_is_reported_as_live(): void
    {
        $res = $this->connect('pk_live_abcdefgh1234', 'sk_live_abcdefgh5678')->assertOk();

        $this->assertSame(['live', 'sk_live_••••5678'], [$res->json('data.mode'), $res->json('data.secretHint')]);
    }

    public function test_the_connection_is_recorded_without_the_keys(): void
    {
        $this->connect()->assertOk();

        $summary = AuditLog::query()->where('entity', 'Integration')->value('summary');
        $this->assertSame('Changed the connected Paystack account (test mode)', $summary);   // the fixture already had one
        $this->assertStringNotContainsString('brandnew', $summary);
    }

    public function test_connecting_for_the_first_time_is_recorded_as_a_connection_and_gets_a_webhook_address(): void
    {
        $this->org()->forceFill(['paystackPublicKey' => null, 'paystackSecretKey' => null, 'paystackWebhookToken' => null, 'paystackConnectedAt' => null])->save();

        $res = $this->connect()->assertOk();

        $this->assertSame('Connected a Paystack account (test mode)', AuditLog::query()->where('entity', 'Integration')->value('summary'));
        $this->assertNotNull($res->json('data.webhookUrl'));
        $this->assertSame(0, Notification::query()->where('title', 'Auto-debit turned off')->count(), 'nothing to turn off');
    }

    public function test_only_the_superadmin_can_connect_or_disconnect_and_nothing_is_kept_otherwise(): void
    {
        $before = $this->org()->paystackSecretKey;

        foreach (['admin', 'ownerA', 'managerA', 'financeA', 'tenantUser'] as $who) {
            $this->connect(as: $this->w->{$who})->assertForbidden();
            $this->as($this->w->{$who})->deleteJson('/api/v1/integrations/paystack')->assertForbidden();
        }

        $this->assertSame($before, $this->org()->paystackSecretKey);
        $this->assertCount(0, $this->paystack->to('/balance'), 'nobody else even got as far as asking Paystack');
    }

    public function test_administrators_can_see_whether_an_account_is_connected_but_nobody_else_can(): void
    {
        $this->as($this->w->admin)->getJson('/api/v1/integrations/paystack')->assertOk()->assertJsonPath('data.connected', true);
        $this->as($this->super)->getJson('/api/v1/integrations/paystack')->assertOk();
        foreach (['ownerA', 'managerA', 'financeA', 'tenantUser'] as $who) {
            $this->as($this->w->{$who})->getJson('/api/v1/integrations/paystack')->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/integrations/paystack')->assertUnauthorized();
    }

    public function test_keys_that_are_not_paystack_keys_are_refused_without_repeating_them(): void
    {
        $cases = [
            ['secretKey', self::NEW_PUBLIC, 'sk_wrong'],
            ['secretKey', self::NEW_PUBLIC, 'password123'],
            ['secretKey', self::NEW_PUBLIC, 'sk_test_short'],
            ['publicKey', 'pk_nonsense', self::NEW_SECRET],
            ['publicKey', self::NEW_SECRET, self::NEW_SECRET],
            ['publicKey', 'pk_live_abcdefgh1234', 'sk_test_abcdefgh5678'],      // one live, one test
        ];

        foreach ($cases as [$field, $public, $secret]) {
            $res = $this->connect($public, $secret)->assertStatus(422)->assertJsonValidationErrors($field);
            $this->assertStringNotContainsString($secret, $res->getContent());
        }
        $this->assertCount(0, $this->paystack->to('/balance'), 'a badly shaped key is not even sent to Paystack');
        $this->assertSame(World::paystackSecret('org_test'), $this->org()->paystackSecretKey);
    }

    public function test_both_keys_are_required(): void
    {
        $this->as($this->super)->putJson('/api/v1/integrations/paystack', [])->assertStatus(422)->assertJsonValidationErrors(['publicKey', 'secretKey']);
        $this->as($this->super)->putJson('/api/v1/integrations/paystack', ['publicKey' => self::NEW_PUBLIC])->assertStatus(422)->assertJsonValidationErrors('secretKey');
    }

    public function test_a_key_paystack_does_not_accept_is_not_kept(): void
    {
        $res = $this->connect('pk_test_goodpublic999', 'sk_test_badsecret9999')->assertStatus(422)->assertJsonPath('errors.secretKey.0', 'Paystack did not accept that secret key.');

        $this->assertStringNotContainsString('badsecret', $res->getContent());
        $this->assertSame(World::paystackSecret('org_test'), $this->org()->paystackSecretKey);
    }

    public function test_when_paystack_cannot_be_reached_nothing_is_kept_and_the_customer_is_told_to_retry(): void
    {
        $this->paystack->unreachable = true;

        $this->connect()->assertStatus(422)->assertJsonPath('errors.secretKey.0', 'We could not reach Paystack to check the key. Try again in a moment.');

        $this->assertSame(World::paystackSecret('org_test'), $this->org()->paystackSecretKey);
    }

    public function test_connecting_is_rate_limited(): void
    {
        foreach (range(1, 6) as $_) {
            $this->connect('pk_test_goodpublic999', 'sk_test_badsecret9999')->assertStatus(422);
        }

        $this->connect()->assertStatus(429);
    }

    public function test_connecting_in_one_organization_changes_no_other(): void
    {
        $other = World::organization('org_two', 'Two Estates');
        $theirs = $other->paystackSecretKey;

        $this->connect()->assertOk();

        $this->assertSame($theirs, $other->fresh()->paystackSecretKey);
        $this->assertNotSame($other->fresh()->paystackWebhookToken, $this->org()->paystackWebhookToken);
    }

    // ---- replacing and disconnecting ------------------------------------------------------------------------------

    private function savedCard(): AutoDebitMandate
    {
        return AutoDebitMandate::query()->create(['id' => 'adm_1', 'tenantId' => 'ten_ada', 'email' => 'ada@tenant.test', 'authorizationCode' => 'AUTH_old', 'cardBrand' => 'visa', 'last4' => '4081',
            'status' => 'active', 'enrolledAt' => now()->subMonth()->toIso8601String()]);
    }

    public function test_reconnecting_the_same_account_changes_nothing_about_saved_cards_or_the_webhook(): void
    {
        $this->savedCard();
        $token = $this->org()->paystackWebhookToken;

        $this->connect('pk_test_otherpublic99', World::paystackSecret('org_test'))->assertOk();

        $this->assertSame('active', AutoDebitMandate::query()->value('status'));
        $this->assertSame($token, $this->org()->paystackWebhookToken);
    }

    public function test_changing_to_a_different_account_turns_off_saved_cards_and_tells_the_tenants(): void
    {
        $this->savedCard();
        $token = $this->org()->paystackWebhookToken;

        $this->connect()->assertOk();

        $card = AutoDebitMandate::query()->firstOrFail();
        $this->assertSame(['cancelled', 'The payment account was changed'], [$card->status, $card->cancelReason]);
        $this->assertSame('Auto-debit turned off', Notification::query()->where('forUserId', 'ten_ada')->value('title'));
        $this->assertSame($token, $this->org()->paystackWebhookToken, 'the webhook address a customer gave Paystack keeps working');
        $this->assertStringContainsString('1 saved card(s) turned off', AuditLog::query()->where('entity', 'Integration')->value('summary'));
        // The old card was revoked with the OLD account's key, because that is whose token it was.
        $this->assertSame(['Bearer '.self::NEW_SECRET, 'Bearer '.World::paystackSecret('org_test')], array_values(array_unique(array_column($this->paystack->calls, 'auth'))));
    }

    public function test_disconnecting_removes_the_keys_the_webhook_and_the_saved_cards(): void
    {
        $this->savedCard();
        $token = $this->org()->paystackWebhookToken;

        $res = $this->as($this->super)->deleteJson('/api/v1/integrations/paystack')->assertOk();

        $this->assertFalse($res->json('data.connected'));
        $org = $this->org();
        $this->assertNull($org->paystackSecretKey);
        $this->assertNull($org->paystackWebhookToken);
        $this->assertSame('cancelled', AutoDebitMandate::query()->value('status'));
        $this->hook('PSK-X', $token, World::paystackSecret('org_test'))->assertNotFound();
        $this->assertSame('Disconnected the Paystack account; 1 saved card(s) turned off', AuditLog::query()->where('entity', 'Integration')->orderByDesc('timestamp')->value('summary'));
    }

    public function test_there_is_nothing_to_disconnect_without_an_account(): void
    {
        $this->org()->forceFill(['paystackSecretKey' => null, 'paystackWebhookToken' => null])->save();

        $this->as($this->super)->deleteJson('/api/v1/integrations/paystack')->assertStatus(409);
    }

    // ---- which key is used -----------------------------------------------------------------------------------------

    public function test_rent_is_collected_with_the_customers_own_key_never_the_platforms(): void
    {
        $payment = $this->paidCheckout();
        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/verify', ['reference' => $payment->gatewayReference])->assertOk();

        $this->assertSame(['Bearer '.World::paystackSecret('org_test')], $this->authsUsed(), 'start and confirm both used the customer\'s key');
        $this->assertNotContains('Bearer sk_test_secret', $this->authsUsed());
        $this->assertSame('approved', $payment->fresh()->status);
    }

    public function test_a_card_setup_its_check_refund_and_charges_all_use_the_customers_key(): void
    {
        $ref = $this->as($this->w->tenantUser)->postJson('/api/v1/auto-debit/setup')->assertOk()->json('data.reference');
        $this->paystack->transaction($ref, FakePaystack::cardTransaction($ref, 50 * 100));
        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/verify', ['reference' => $ref])->assertOk();

        $this->assertNotEmpty($this->paystack->to('/refund'));
        $this->assertSame(['Bearer '.World::paystackSecret('org_test')], $this->authsUsed());

        $this->paystack->calls = [];
        $this->artisan('pms:auto-debit')->assertSuccessful();
        foreach ($this->paystack->calls as $call) {
            $this->assertSame('Bearer '.World::paystackSecret('org_test'), $call['auth'], $call['url']);
        }
    }

    public function test_without_a_connected_account_there_are_no_online_payments_even_though_the_platform_has_keys(): void
    {
        $this->org()->forceFill(['paystackSecretKey' => null])->save();
        $this->assertSame('sk_test_secret', config('services.paystack.secret_key'), 'the platform does have a key');

        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id])->assertStatus(503);
        $this->as($this->w->tenantUser)->postJson('/api/v1/auto-debit/setup')->assertStatus(503);
        $this->assertFalse($this->as($this->super)->getJson('/api/v1/bootstrap')->json('data.integrations.paystack.configured'));
        $this->assertSame([], $this->paystack->calls, 'and nothing was sent to Paystack at all');
    }

    public function test_the_bootstrap_says_whether_this_customer_has_online_payments(): void
    {
        $this->assertTrue($this->as($this->super)->getJson('/api/v1/bootstrap')->json('data.integrations.paystack.configured'));

        $other = World::organization('org_two', 'Two Estates');
        $theirs = $this->tenancy->run($other, fn () => World::user('superadmin', 'chief@two.test'));
        $other->forceFill(['paystackSecretKey' => null])->save();

        $this->assertFalse($this->as($theirs)->getJson('/api/v1/bootstrap')->json('data.integrations.paystack.configured'));
    }

    public function test_each_customer_uses_its_own_key_when_one_process_serves_several(): void
    {
        $other = World::organization('org_two', 'Two Estates');
        $service = app(PaystackService::class);

        $this->tenancy->run($this->w->organization, fn () => $service->fetchTransaction('REF-A'));
        $this->tenancy->run($other, fn () => $service->fetchTransaction('REF-B'));
        $this->tenancy->run($this->w->organization, fn () => $service->fetchTransaction('REF-A2'));

        $this->assertSame(
            ['Bearer '.World::paystackSecret('org_test'), 'Bearer '.World::paystackSecret('org_two'), 'Bearer '.World::paystackSecret('org_test')],
            array_column($this->paystack->calls, 'auth'),
        );
    }

    public function test_a_key_that_was_just_changed_is_used_at_once(): void
    {
        $service = app(PaystackService::class);
        $service->fetchTransaction('REF-1');

        $this->connect()->assertOk();
        $this->paystack->calls = [];
        $service->fetchTransaction('REF-2');

        $this->assertSame(['Bearer '.self::NEW_SECRET], array_column($this->paystack->calls, 'auth'));
    }

    public function test_a_stored_key_that_cannot_be_decrypted_counts_as_no_account_instead_of_breaking_everything(): void
    {
        DB::table('organizations')->where('id', 'org_test')->update(['paystackSecretKey' => 'not-a-valid-payload']);

        $this->assertFalse(app(PaystackService::class)->configured());
        $this->as($this->w->tenantUser)->postJson('/api/v1/payments/paystack/initialize', ['invoiceId' => $this->w->invoice->id])->assertStatus(503);
    }

    public function test_what_customers_pay_us_always_goes_through_the_platforms_own_account(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'trialEndsAt' => now()->addDays(5)->toIso8601String()])->save();

        $this->as($this->super)->postJson('/api/v1/billing/subscribe', ['plan' => 'growth'])->assertOk();

        $this->assertSame(['Bearer sk_test_secret'], $this->authsUsed(), 'the customer\'s own key never pays for the customer\'s own subscription');
    }

    public function test_with_no_customer_being_acted_for_there_is_no_key_at_all_rather_than_the_platforms(): void
    {
        $this->tenancy->set(null);

        $this->assertFalse(app(PaystackService::class)->configured());
        $this->assertTrue(app(PaystackService::class)->platform()->configured(), 'only the platform instance has the platform\'s key');
    }

    public function test_the_platform_account_never_serves_rent_even_when_the_customer_has_no_keys(): void
    {
        $platform = app(PaystackService::class)->platform();
        $this->assertTrue($platform->configured(), 'the platform instance works');

        $this->org()->forceFill(['paystackSecretKey' => null])->save();

        $this->assertFalse(app(PaystackService::class)->configured(), 'but the ordinary instance does not borrow its key');
    }

    // ---- webhooks --------------------------------------------------------------------------------------------------

    public function test_a_customers_webhook_settles_its_payment_when_signed_with_its_own_key(): void
    {
        $payment = $this->paidCheckout();

        $this->hook($payment->gatewayReference, World::paystackToken('org_test'), World::paystackSecret('org_test'))->assertOk();

        $this->assertSame('approved', $payment->fresh()->status);
    }

    public function test_a_signature_made_with_any_other_key_is_refused(): void
    {
        $payment = $this->paidCheckout();
        $other = World::organization('org_two', 'Two Estates');

        foreach (['sk_test_secret', World::paystackSecret('org_two'), 'sk_test_attacker000'] as $secret) {
            $this->hook($payment->gatewayReference, World::paystackToken('org_test'), $secret)->assertUnauthorized();
        }
        $this->assertSame('initiated', $payment->fresh()->status);
    }

    public function test_an_unknown_or_malformed_webhook_address_is_not_found(): void
    {
        $this->hook('PSK-1', str_repeat('z', 40), World::paystackSecret('org_test'))->assertNotFound();
        $this->hook('PSK-1', 'short', World::paystackSecret('org_test'))->assertNotFound();
        $this->hook('PSK-1', str_repeat('!', 40), World::paystackSecret('org_test'))->assertNotFound();
    }

    public function test_one_customers_webhook_cannot_settle_another_customers_payment(): void
    {
        $other = World::organization('org_two', 'Two Estates');
        $theirs = $this->tenancy->run($other, fn () => Payment::query()->create([
            'id' => 'pay_theirs', 'code' => 'PAY-T', 'invoiceId' => 'inv_theirs', 'type' => 'rent', 'method' => 'online', 'amount' => 1_000, 'paymentDate' => now()->toDateString(),
            'reference' => 'PSK-THEIRS', 'gateway' => 'paystack', 'gatewayReference' => 'PSK-THEIRS', 'status' => 'initiated', 'submittedAt' => now()->toIso8601String(),
        ]));
        $this->paystack->transaction('PSK-THEIRS', FakePaystack::cardTransaction('PSK-THEIRS', 1_000 * 100));

        // Organization A's webhook, correctly signed, names organization B's payment.
        $this->hook('PSK-THEIRS', World::paystackToken('org_test'), World::paystackSecret('org_test'))->assertOk();

        $this->assertSame('initiated', $this->tenancy->withoutScope(fn () => Payment::query()->find($theirs->id))->status);
    }

    public function test_a_subscription_payment_arriving_on_a_customers_webhook_is_ignored(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'trialEndsAt' => now()->addDays(5)->toIso8601String()])->save();
        $reference = $this->as($this->super)->postJson('/api/v1/billing/subscribe', ['plan' => 'growth'])->assertOk()->json('data.reference');
        $this->paystack->transaction($reference, FakePaystack::cardTransaction($reference, 30_000 * 100));

        $this->hook($reference, World::paystackToken('org_test'), World::paystackSecret('org_test'))->assertOk();

        $this->assertSame('initiated', BillingCharge::query()->where('reference', $reference)->value('status'));
        $this->assertSame('trialing', $this->org()->planState());
    }

    public function test_the_platform_webhook_still_settles_subscription_payments(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'trialEndsAt' => now()->addDays(5)->toIso8601String()])->save();
        $reference = $this->as($this->super)->postJson('/api/v1/billing/subscribe', ['plan' => 'growth'])->assertOk()->json('data.reference');
        $this->paystack->transaction($reference, FakePaystack::cardTransaction($reference, 30_000 * 100));

        $this->platformHook($reference)->assertOk();

        $this->assertSame('subscribed', $this->org()->planState());
        $this->assertSame(1, Subscription::query()->where('status', 'active')->count());
    }

    public function test_the_platform_webhook_does_not_settle_rent_for_a_customer_with_its_own_keys(): void
    {
        $payment = $this->paidCheckout();

        $this->platformHook($payment->gatewayReference)->assertOk();

        $this->assertSame('initiated', $payment->fresh()->status, 'that customer\'s rent belongs on that customer\'s webhook');
    }

    public function test_the_platform_webhook_still_serves_a_customer_that_never_got_keys_of_its_own(): void
    {
        $this->org()->forceFill(['paystackSecretKey' => 'sk_test_secret'])->save();         // set up before customers had keys of their own
        $payment = $this->paidCheckout();

        $this->platformHook($payment->gatewayReference)->assertOk();

        $this->assertSame('approved', $payment->fresh()->status);
    }

    public function test_the_platform_webhook_refuses_a_signature_made_with_a_customers_key(): void
    {
        $payment = $this->paidCheckout();

        $this->platformHook($payment->gatewayReference, World::paystackSecret('org_test'))->assertUnauthorized();
        $this->assertSame('initiated', $payment->fresh()->status);
    }

    public function test_events_other_than_a_successful_charge_are_acknowledged_and_ignored(): void
    {
        $payment = $this->paidCheckout();

        $this->hook($payment->gatewayReference, World::paystackToken('org_test'), World::paystackSecret('org_test'), ['event' => 'charge.failed'])->assertOk();

        $this->assertSame('initiated', $payment->fresh()->status);
    }

    // ---- the demo organization -------------------------------------------------------------------------------------

    public function test_the_connection_helpers_describe_an_account_with_no_webhook_when_not_connected(): void
    {
        $this->as($this->super)->deleteJson('/api/v1/integrations/paystack')->assertOk();

        $res = $this->as($this->super)->getJson('/api/v1/integrations/paystack')->assertOk();

        $this->assertSame([false, null, null, null, null], [$res->json('data.connected'), $res->json('data.mode'), $res->json('data.publicKey'), $res->json('data.secretHint'), $res->json('data.webhookUrl')]);
    }
}

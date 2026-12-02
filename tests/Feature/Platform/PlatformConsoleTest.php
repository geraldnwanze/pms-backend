<?php

namespace Tests\Feature\Platform;

use App\Models\AuditLog;
use App\Models\BillingCharge;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PlatformAction;
use App\Models\Subscription;
use App\Models\Unit;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\PmsTestCase;
use Tests\Support\FakePaystack;
use Tests\Support\World;

/** The platform console: for the people who run the service. It sees customers' business, never their data, and every change is logged. */
class PlatformConsoleTest extends PmsTestCase
{
    private User $operator;

    private Tenancy $tenancy;

    protected function setUp(): void
    {
        parent::setUp();

        World::freezeAt('2026-12-10 10:00:00');
        $this->tenancy = app(Tenancy::class);
        $this->operator = $this->tenancy->run(null, fn () => User::query()->create([
            'id' => 'opr_ola', 'name' => 'Ola Operator', 'email' => 'ola@platform.test', 'role' => 'operator', 'password' => 'password',
            'avatarColor' => '#334155', 'status' => 'active', 'emailVerifiedAt' => now()->toIso8601String(),
        ]));
    }

    private function api(string $method, string $uri, array $data = [], ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->operator)->json($method, "/api/v1/{$uri}", $data);
    }

    private function org(string $id = 'org_test'): Organization
    {
        return $this->tenancy->withoutScope(fn () => Organization::query()->findOrFail($id));
    }

    /** A second customer in a chosen commercial state, with an owner. */
    private function customer(string $id, string $name, array $state = [], ?string $ownerEmail = null): Organization
    {
        $org = World::organization($id, $name);
        $org->forceFill($state + ['plan' => 'growth'])->save();
        $this->tenancy->run($org, fn () => World::user('superadmin', $ownerEmail ?? "owner.{$id}@x.test"));

        return $org;
    }

    private function trialing(int $days): array
    {
        return ['subscribedAt' => null, 'paidUntil' => null, 'trialEndsAt' => now()->addDays($days)->toIso8601String()];
    }

    private function paying(int $paidForDays = 20): array
    {
        return ['subscribedAt' => now()->subMonth()->toIso8601String(), 'trialEndsAt' => null, 'paidUntil' => now()->addDays($paidForDays)->toIso8601String()];
    }

    private function subscription(Organization $org, string $plan, string $status = 'active', bool $cancelling = false): Subscription
    {
        return $this->tenancy->run($org, fn () => Subscription::query()->create([
            'id' => 'sub_'.$org->id, 'plan' => $plan, 'status' => $status, 'email' => "owner.{$org->id}@x.test", 'authorizationCode' => 'AUTH_secret_'.$org->id, 'cardBrand' => 'visa', 'last4' => '4081',
            'currentPeriodStart' => now()->subDays(10)->toIso8601String(), 'currentPeriodEnd' => now()->addDays(20)->toIso8601String(), 'startedAt' => now()->subMonth()->toIso8601String(),
            'cancelAtPeriodEnd' => $cancelling, 'failedAttempts' => 0, 'createdAt' => now()->toIso8601String(),
        ]));
    }

    // ---- who can come in ---------------------------------------------------------------------------------------

    private const ROUTES = [
        ['GET', 'platform/overview'], ['GET', 'platform/organizations'], ['GET', 'platform/organizations/org_test'], ['GET', 'platform/activity'],
        ['POST', 'platform/organizations/org_test/suspend', ['note' => 'testing']], ['POST', 'platform/organizations/org_test/restore'],
        ['POST', 'platform/organizations/org_test/extend-trial', ['days' => 5]], ['POST', 'platform/organizations/org_test/extend-paid', ['days' => 5]],
        ['PUT', 'platform/organizations/org_test/plan', ['plan' => 'growth', 'mode' => 'plan']],
    ];

    public function test_only_a_platform_operator_gets_into_the_console_never_any_customer_role_not_even_the_superadmin(): void
    {
        $this->tenancy->run($this->w->organization, fn () => World::user('superadmin', 'boss@pms.test'));
        $boss = User::withoutGlobalScopes()->where('email', 'boss@pms.test')->firstOrFail();

        foreach ([$boss, $this->w->admin, $this->w->ownerA, $this->w->managerA, $this->w->financeA, $this->w->tenantUser, $this->w->stranger] as $user) {
            foreach (self::ROUTES as $route) {
                [$method, $uri, $data] = $route + [2 => []];
                $this->api($method, $uri, $data, $user)->assertForbidden();
            }
        }
        $this->assertNull(Organization::query()->find('org_test')->suspendedReason, 'and nothing happened');
        $this->assertSame(0, PlatformAction::query()->count());
    }

    public function test_the_console_needs_a_sign_in(): void
    {
        foreach (self::ROUTES as $route) {
            [$method, $uri, $data] = $route + [2 => []];
            $this->app['auth']->forgetGuards();
            $this->json($method, "/api/v1/{$uri}", $data)->assertUnauthorized();
        }
    }

    public function test_an_operator_is_only_someone_with_the_operator_role_and_no_customer(): void
    {
        $this->assertTrue($this->operator->isPlatformOperator());
        $this->assertFalse($this->w->admin->isPlatformOperator());

        $impostor = $this->w->admin->replicate();
        $impostor->forceFill(['role' => 'operator', 'organizationId' => 'org_test']);
        $this->assertFalse($impostor->isPlatformOperator(), 'the role alone is not enough: an operator belongs to no customer');
        $this->assertNotContains('operator', User::ADMIN_ROLES);
    }

    public function test_an_operator_signs_in_like_anyone_and_it_does_not_trip_over_having_no_customer(): void
    {
        $res = $this->postJson('/api/v1/auth/login', ['email' => 'ola@platform.test', 'password' => 'password'])->assertOk();

        $this->withToken($res->json('data.token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.role', 'operator');
        $this->assertSame(0, AuditLog::query()->count(), 'sign-in is in a customer\'s trail, and an operator has none');
    }

    public function test_an_operators_role_is_never_recomputed_from_memberships(): void
    {
        $this->assertSame('operator', $this->operator->recomputeRole());
        $this->assertSame('operator', $this->operator->fresh()->role);
    }

    public function test_an_operator_can_reach_none_of_a_customers_data(): void
    {
        $boot = $this->api('GET', 'bootstrap')->assertOk();
        foreach (['properties', 'units', 'tenants', 'leases', 'invoices', 'payments', 'maintenance'] as $collection) {
            $this->assertSame([], $boot->json("data.{$collection}"), $collection);
        }
        $this->assertSame(['opr_ola'], array_column($boot->json('data.users'), 'id'), 'the only person they can see is themselves');
        $this->assertNull($boot->json('data.plan'));

        foreach (['properties', 'tenants', 'invoices', 'payments', 'units'] as $resource) {
            $list = $this->api('GET', $resource);
            $this->assertContains($list->status(), [200, 403], $resource);
            $this->assertSame([], $list->status() === 200 ? $list->json('data') : [], "{$resource} must be empty or refused");
            $this->assertContains($this->api('GET', "{$resource}/{$this->w->pA->id}")->status(), [403, 404], $resource);
        }
        $this->api('POST', 'properties', ['name' => 'Mine now', 'type' => 'residential', 'address' => '1 Road', 'city' => 'Lagos', 'state' => 'Lagos', 'country' => 'Nigeria'])->assertForbidden();
        $this->api('GET', 'billing')->assertForbidden();
        $this->api('GET', 'integrations/paystack')->assertForbidden();
        $this->api('PUT', 'modules/reports', ['enabled' => false])->assertForbidden();
    }

    // ---- reading ------------------------------------------------------------------------------------------------

    public function test_the_overview_counts_customers_by_state_and_totals_what_comes_in(): void
    {
        $this->w->organization->forceFill($this->paying() + ['plan' => 'growth'])->save();                                    // subscribed (by arrangement)
        $payingStarter = $this->customer('org_s', 'Starter Co', $this->paying() + ['plan' => 'starter']);
        $payingScale = $this->customer('org_c', 'Scale Co', $this->paying() + ['plan' => 'scale']);
        $this->subscription($payingStarter, 'starter');
        $this->subscription($payingScale, 'scale');
        $cancelling = $this->customer('org_x', 'Leaving Co', $this->paying() + ['plan' => 'growth']);
        $this->subscription($cancelling, 'growth', cancelling: true);
        $late = $this->customer('org_l', 'Late Co', ['plan' => 'growth', 'subscribedAt' => now()->subMonth()->toIso8601String(), 'trialEndsAt' => null, 'paidUntil' => now()->subDays(3)->toIso8601String()]);
        $this->subscription($late, 'growth', 'past_due');
        $this->customer('org_t', 'Trial Co', $this->trialing(2));
        $this->customer('org_e', 'Gone Co', ['subscribedAt' => null, 'paidUntil' => null, 'trialEndsAt' => now()->subDays(5)->toIso8601String()]);
        $this->customer('org_z', 'Suspended Co', $this->paying() + ['status' => 'suspended']);
        $this->tenancy->run($payingScale, fn () => BillingCharge::query()->create(['id' => 'chg_1', 'subscriptionId' => 'sub_org_c', 'reference' => 'SBN-1', 'kind' => 'renewal', 'plan' => 'scale', 'amount' => 80_000, 'status' => 'success',
            'createdAt' => now()->subDays(5)->toIso8601String(), 'paidAt' => now()->subDays(5)->toIso8601String()]));
        $this->tenancy->run($payingScale, fn () => BillingCharge::query()->create(['id' => 'chg_2', 'subscriptionId' => 'sub_org_c', 'reference' => 'SBN-2', 'kind' => 'renewal', 'plan' => 'scale', 'amount' => 80_000, 'status' => 'success',
            'createdAt' => now()->subDays(45)->toIso8601String(), 'paidAt' => now()->subDays(45)->toIso8601String()]));
        $this->tenancy->run($payingScale, fn () => BillingCharge::query()->create(['id' => 'chg_3', 'subscriptionId' => 'sub_org_c', 'reference' => 'SBC-3', 'kind' => 'card', 'plan' => 'scale', 'amount' => 50, 'status' => 'success',
            'createdAt' => now()->subDays(1)->toIso8601String(), 'paidAt' => now()->subDays(1)->toIso8601String()]));

        $o = $this->api('GET', 'platform/overview')->assertOk()->json('data');

        $this->assertSame(8, $o['customers']['total']);
        $this->assertSame([1, 7], [$o['customers']['suspended'], $o['customers']['active']]);
        $this->assertSame(['trialing' => 1, 'subscribed' => 5, 'past_due' => 1, 'lapsed' => 0, 'expired' => 1], $o['customers']['byState']);
        $this->assertSame(10_000 + 80_000, $o['mrr'], 'Starter and Scale run; the one that is leaving and the late one are not counted');
        $this->assertSame(4, $o['payingByCard']);
        $this->assertSame(30_000, $o['atRiskAmount']);
        $this->assertSame(80_000, $o['collectedLast30Days'], 'last month only, and a card check is not revenue');
        $this->assertSame([['id' => 'org_l', 'name' => 'Late Co', 'state' => 'past_due', 'daysOverdue' => 3]], $o['atRisk']);
        $this->assertSame([['id' => 'org_t', 'name' => 'Trial Co', 'daysLeft' => 2]], $o['trialsEnding']);
    }

    public function test_the_overview_counts_new_signups(): void
    {
        $this->w->organization->forceFill(['createdAt' => now()->subDays(40)->toIso8601String()])->save();
        $this->customer('org_new', 'New Co')->forceFill(['createdAt' => now()->subDays(2)->toIso8601String()])->save();
        $this->customer('org_mid', 'Mid Co')->forceFill(['createdAt' => now()->subDays(20)->toIso8601String()])->save();

        $o = $this->api('GET', 'platform/overview')->json('data');

        $this->assertSame([1, 2], [$o['signups']['last7Days'], $o['signups']['last30Days']]);
    }

    public function test_the_customer_list_shows_each_customer_with_its_plan_state_size_and_owner(): void
    {
        $this->customer('org_big', 'Big Estates', $this->paying(), 'ceo@big.test');
        $this->tenancy->run($this->org('org_big'), function () {
            foreach (range(1, 4) as $i) {
                Unit::query()->create(['id' => "big_u{$i}", 'code' => "B{$i}", 'status' => 'available']);
            }
        });

        $rows = collect($this->api('GET', 'platform/organizations')->assertOk()->json('data'))->keyBy('id');

        $big = $rows['org_big'];
        $this->assertSame(['Big Estates', 'subscribed', 'Growth', 4, 'ceo@big.test', 'active'], [$big['name'], $big['state'], $big['planName'], $big['units'], $big['ownerEmail'], $big['status']]);
        $this->assertSame(['enterprise', 'subscribed', 2], [$rows['org_test']['plan'], $rows['org_test']['state'], $rows['org_test']['units']]);
        $this->assertTrue($big['paystack']['connected']);
    }

    public function test_the_list_can_be_searched_and_filtered_and_paged(): void
    {
        $this->customer('org_a', 'Alpha Homes', $this->trialing(5), 'a@alpha.test');
        $this->customer('org_b', 'Bravo Homes', $this->paying(), 'b@bravo.test');
        $this->customer('org_c', 'Charlie Lets', ['status' => 'suspended', 'subscribedAt' => null, 'paidUntil' => null, 'trialEndsAt' => now()->subDay()->toIso8601String()], 'c@charlie.test');

        $ids = fn (string $query) => collect($this->api('GET', "platform/organizations?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame(['org_a', 'org_b'], $ids('search=homes'));
        $this->assertSame(['org_c'], $ids('search=CHARLIE'));
        $this->assertSame(['org_b'], $ids('search=b@bravo'), 'by the owner\'s email');
        $this->assertSame(['org_a'], $ids('state=trialing'));
        $this->assertSame(['org_c'], $ids('state=expired'));
        $this->assertSame(['org_c'], $ids('status=suspended'));
        $this->assertSame(['org_b', 'org_test'], $ids('state=subscribed'));

        $page = $this->api('GET', 'platform/organizations?perPage=2&page=2')->assertOk();
        $this->assertSame(2, $page->json('meta.perPage'));
        $this->assertSame([4, 2, 2], [$page->json('meta.total'), $page->json('meta.pages'), count($page->json('data'))]);
    }

    public function test_the_list_refuses_filters_it_does_not_know(): void
    {
        $this->api('GET', 'platform/organizations?state=nonsense')->assertStatus(422);
        $this->api('GET', 'platform/organizations?status=gone')->assertStatus(422);
        $this->api('GET', 'platform/organizations?perPage=5000')->assertStatus(422);
    }

    public function test_a_customer_is_shown_with_its_business_and_never_its_own_data_or_secrets(): void
    {
        $this->tenancy->run($this->w->organization, fn () => World::user('superadmin', 'boss@pms.test'));
        $sub = $this->subscription($this->w->organization, 'growth');
        $this->tenancy->run($this->w->organization, fn () => BillingCharge::query()->create(['id' => 'chg_a', 'subscriptionId' => $sub->id, 'reference' => 'SBN-A', 'kind' => 'subscribe', 'plan' => 'growth', 'amount' => 30_000, 'status' => 'success',
            'createdAt' => now()->toIso8601String(), 'paidAt' => now()->toIso8601String()]));

        $res = $this->api('GET', 'platform/organizations/org_test')->assertOk();

        $d = $res->json('data');
        $this->assertSame(['Test Organization', 'active'], [$d['name'], $d['status']]);
        $this->assertSame(['active', 'Visa •••• 4081'], [$d['plan']['subscription']['status'], $d['plan']['subscription']['card']['label']]);
        $this->assertSame(['properties' => 2, 'units' => 2, 'tenants' => 2, 'users' => 8], $d['counts']);
        $this->assertSame(['boss@pms.test'], array_column($d['owners'], 'email'));
        $this->assertSame([30_000, 'success'], [$d['charges'][0]['amount'], $d['charges'][0]['status']]);
        $this->assertSame(['connected' => true, 'mode' => 'test'], $d['paystack']);

        $body = $res->getContent();
        foreach (['Alpha Court', 'Beta Heights', 'Ada Obi', 'Bee Okoro', 'ada@tenant.test', 'AUTH_secret', World::paystackSecret('org_test'), World::paystackToken('org_test'), 'authorizationCode', 'paystackSecretKey'] as $private) {
            $this->assertStringNotContainsString($private, $body, "the console must not show {$private}");
        }
    }

    public function test_the_customer_list_and_overview_never_show_a_key_a_token_or_the_customers_data(): void
    {
        $this->subscription($this->w->organization, 'growth');

        foreach (['platform/organizations', 'platform/overview', 'platform/activity'] as $uri) {
            $body = $this->api('GET', $uri)->assertOk()->getContent();
            foreach (['Alpha Court', 'Ada Obi', 'ada@tenant.test', 'AUTH_secret', World::paystackSecret('org_test'), World::paystackToken('org_test'), 'paystackSecretKey', 'authorizationCode', '"secret"'] as $private) {
                $this->assertStringNotContainsString($private, $body, "{$uri} must not show {$private}");
            }
        }
    }

    public function test_an_admin_with_no_customer_is_not_an_operator_and_is_refused(): void
    {
        $stray = $this->tenancy->run(null, fn () => User::query()->create([
            'id' => 'usr_stray', 'name' => 'Stray Admin', 'email' => 'stray@pms.test', 'role' => 'admin', 'password' => 'password', 'avatarColor' => '#000', 'status' => 'active',
        ]));

        $this->assertNull($stray->organizationId);
        $this->assertFalse($stray->isPlatformOperator(), 'having no customer is not enough: the role must be operator');
        $this->api('GET', 'platform/overview', [], $stray)->assertForbidden();
    }

    public function test_an_unknown_customer_is_not_found(): void
    {
        $this->api('GET', 'platform/organizations/org_nobody')->assertNotFound();
        $this->api('POST', 'platform/organizations/org_nobody/suspend', ['note' => 'x y z'])->assertNotFound();
    }

    // ---- suspending and restoring --------------------------------------------------------------------------------

    public function test_suspending_locks_the_customer_out_and_records_who_did_it_and_why(): void
    {
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Chargeback dispute, ticket 4411'])->assertOk()->assertJsonPath('data.status', 'suspended');

        $org = $this->org();
        $this->assertSame(['suspended', 'operator', 'Chargeback dispute, ticket 4411'], [$org->status, $org->suspendedReason, $org->suspensionNote]);
        $this->assertNotNull($org->suspendedAt);

        // Everyone in it is shut out, the owner included: this is not an unpaid bill, so there is no way in to pay.
        $this->as($this->w->tenantUser)->getJson('/api/v1/bootstrap')->assertForbidden()->assertJsonPath('errors.account.0', 'suspended');
        $this->tenancy->run($this->w->organization, fn () => World::user('superadmin', 'boss@pms.test'));
        $this->postJson('/api/v1/auth/login', ['email' => 'boss@pms.test', 'password' => 'password'])->assertStatus(422);

        $log = PlatformAction::query()->firstOrFail();
        $this->assertSame(['opr_ola', 'Ola Operator', 'org_test', 'suspend'], [$log->operatorId, $log->operatorName, $log->organizationId, $log->action]);
        $this->assertSame('Suspended Test Organization: Chargeback dispute, ticket 4411', $log->summary);
    }

    public function test_the_customers_own_audit_trail_says_platform_support_did_it_and_never_which_operator_or_the_private_note_is_fine_to_keep(): void
    {
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Fraud review'])->assertOk();

        $entry = AuditLog::query()->where('entity', 'Organization')->firstOrFail();

        $this->assertSame('system', $entry->userId);
        $this->assertStringStartsWith('Platform support: Suspended', $entry->summary);
        $this->assertStringNotContainsString('Ola', $entry->summary);
        $this->assertStringNotContainsString('ola@platform.test', $entry->summary);
    }

    public function test_a_note_is_required_to_suspend_and_a_suspended_customer_cannot_be_suspended_again(): void
    {
        $this->api('POST', 'platform/organizations/org_test/suspend', [])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'ab'])->assertStatus(422);
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => str_repeat('x', 501)])->assertStatus(422);
        $this->assertSame('active', $this->org()->status);

        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'First time'])->assertOk();
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Second time'])->assertStatus(409);
        $this->assertSame(1, PlatformAction::query()->count());
    }

    public function test_restoring_lets_everyone_back_in_tells_the_owner_and_clears_the_suspension(): void
    {
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Review'])->assertOk();

        $this->api('POST', 'platform/organizations/org_test/restore')->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('meta.warning', null);

        $org = $this->org();
        $this->assertSame(['active', null, null, null], [$org->status, $org->suspendedReason, $org->suspendedAt, $org->suspensionNote]);
        $this->as($this->w->tenantUser)->getJson('/api/v1/bootstrap')->assertOk();
        $this->assertContains('Your account is active again', Notification::query()->pluck('title')->all());
        $this->assertSame(['suspend', 'restore'], PlatformAction::query()->orderBy('createdAt')->orderBy('id')->pluck('action')->sortBy(fn ($a) => $a === 'suspend' ? 0 : 1)->values()->all());
    }

    public function test_restoring_a_customer_that_is_not_suspended_is_refused(): void
    {
        $this->api('POST', 'platform/organizations/org_test/restore')->assertStatus(409);
    }

    public function test_restoring_a_customer_that_is_still_overdue_warns_it_will_be_suspended_again_and_extending_in_the_same_step_avoids_that(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => now()->subMonths(2)->toIso8601String(), 'trialEndsAt' => null,
            'paidUntil' => now()->subDays(20)->toIso8601String(), 'status' => 'suspended', 'suspendedReason' => 'non-payment'])->save();

        $this->api('POST', 'platform/organizations/org_test/restore')->assertOk()
            ->assertJsonPath('meta.warning', 'This customer is still overdue, so it will be suspended again at the next daily run unless it pays or you extend its paid period.');

        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Again'])->assertOk();
        $this->api('POST', 'platform/organizations/org_test/restore', ['extendDays' => 10])->assertOk()->assertJsonPath('meta.warning', null);

        $this->assertSame('2026-12-20', Carbon::parse($this->org()->paidUntil)->toDateString(), 'ten days from today, because the old date was long past');
        $this->assertSame('subscribed', $this->org()->planState());
    }

    public function test_an_account_the_operator_restored_is_not_suspended_again_by_the_daily_billing_run_while_it_has_time(): void
    {
        $org = $this->w->organization;
        $org->forceFill(['plan' => 'growth', 'subscribedAt' => now()->subMonths(2)->toIso8601String(), 'trialEndsAt' => null, 'paidUntil' => now()->subDays(20)->toIso8601String(),
            'status' => 'suspended', 'suspendedReason' => 'non-payment'])->save();
        $this->subscription($org, 'growth', 'past_due')->forceFill(['currentPeriodEnd' => now()->subDays(20)->toIso8601String(), 'failedAttempts' => 4])->save();

        $this->api('POST', 'platform/organizations/org_test/restore', ['extendDays' => 7])->assertOk();
        $this->artisan('pms:bill-subscriptions')->assertSuccessful();

        $this->assertSame('active', $this->org()->status);
    }

    public function test_a_customer_an_operator_suspended_is_not_charged_and_stays_suspended(): void
    {
        $org = $this->w->organization;
        $org->forceFill(['plan' => 'growth'] + $this->paying())->save();
        $sub = $this->subscription($org, 'growth');
        $sub->forceFill(['currentPeriodEnd' => now()->subDay()->toIso8601String()])->save();
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Fraud review'])->assertOk();

        $this->artisan('pms:bill-subscriptions')->assertSuccessful();

        $this->assertSame([], $this->paystack->to('/transaction/charge_authorization'), 'nothing was charged');
        $this->assertSame(['suspended', 'operator'], [$this->org()->status, $this->org()->suspendedReason]);
    }

    public function test_a_payment_does_not_lift_a_suspension_an_operator_made(): void
    {
        $org = $this->w->organization;
        $org->forceFill(['plan' => 'growth'] + $this->paying())->save();
        $this->subscription($org, 'growth');
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Fraud review'])->assertOk();

        // Even a payment that reaches the customer's account (a late webhook, say) restores nothing: only an operator can.
        $this->tenancy->run($org, function () {
            $charge = BillingCharge::query()->create(['id' => 'chg_late', 'subscriptionId' => 'sub_org_test', 'reference' => 'SBN-LATE', 'kind' => 'renewal', 'plan' => 'growth', 'amount' => 30_000, 'status' => 'pending', 'createdAt' => now()->toIso8601String()]);
            $this->paystack->transaction($charge->reference, FakePaystack::cardTransaction($charge->reference, 30_000 * 100));
            app(SubscriptionService::class)->complete($charge->reference);
        });

        $this->assertSame('suspended', $this->org()->status);
    }

    // ---- extending, changing plan ----------------------------------------------------------------------------------

    public function test_the_trial_of_a_customer_on_one_can_be_extended_and_one_that_ran_out_is_given_a_fresh_start(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth'] + $this->trialing(3))->save();
        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 10])->assertOk();
        $this->assertSame(13, $this->org()->trialDaysLeft(), 'ten days on top of what was left');

        $this->w->organization->forceFill(['subscribedAt' => null, 'trialEndsAt' => now()->subDays(9)->toIso8601String()])->save();
        $this->assertSame('expired', $this->org()->planState());
        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 7])->assertOk();

        $this->assertSame(['trialing', 7], [$this->org()->planState(), $this->org()->trialDaysLeft()]);
        $this->assertContains('Your trial has been extended', Notification::query()->pluck('title')->all());
        $this->assertSame(2, PlatformAction::query()->where('action', 'extend-trial')->count());
    }

    public function test_a_trial_without_a_plan_gets_the_trial_plan(): void
    {
        $this->w->organization->forceFill(['plan' => null, 'subscribedAt' => null, 'trialEndsAt' => null, 'paidUntil' => null])->save();

        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 5])->assertOk();

        $this->assertSame(['growth', 'trialing'], [$this->org()->plan, $this->org()->planState()]);
    }

    public function test_a_paying_customer_cannot_have_its_trial_extended_and_is_pointed_at_its_paid_period(): void
    {
        $this->w->organization->forceFill($this->paying() + ['plan' => 'growth'])->save();

        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 5])->assertStatus(409)
            ->assertJsonPath('message', 'This customer is paying, so extend its paid period instead of its trial.');
    }

    public function test_extending_the_paid_period_moves_the_next_charge_and_ends_the_chasing(): void
    {
        $org = $this->w->organization;
        $org->forceFill(['plan' => 'growth', 'subscribedAt' => now()->subMonths(2)->toIso8601String(), 'trialEndsAt' => null, 'paidUntil' => now()->subDays(4)->toIso8601String()])->save();
        $sub = $this->subscription($org, 'growth', 'past_due');
        $sub->forceFill(['currentPeriodEnd' => now()->subDays(4)->toIso8601String(), 'failedAttempts' => 2, 'nextAttemptAt' => now()->toIso8601String()])->save();

        $this->api('POST', 'platform/organizations/org_test/extend-paid', ['days' => 14])->assertOk();

        $sub = Subscription::query()->firstOrFail();
        $this->assertSame(['active', 0, null, '2026-12-24'], [$sub->status, $sub->failedAttempts, $sub->nextAttemptAt, Carbon::parse($sub->currentPeriodEnd)->toDateString()]);
        $this->assertSame('2026-12-24', Carbon::parse($this->org()->paidUntil)->toDateString());
        $this->assertSame('subscribed', $this->org()->planState());
        $this->assertContains('Your subscription has been extended', Notification::query()->pluck('title')->all());
    }

    public function test_extending_a_period_still_running_adds_to_its_end_not_to_today(): void
    {
        $this->w->organization->forceFill($this->paying(20) + ['plan' => 'growth'])->save();

        $this->api('POST', 'platform/organizations/org_test/extend-paid', ['days' => 5])->assertOk();

        $this->assertSame('2026-12-35' === '' ? '' : '2027-01-04', Carbon::parse($this->org()->paidUntil)->toDateString());
    }

    public function test_a_customer_with_no_paid_period_has_nothing_to_extend(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth'] + $this->trialing(5))->save();

        $this->api('POST', 'platform/organizations/org_test/extend-paid', ['days' => 5])->assertStatus(409);
        $this->w->organization->forceFill(['subscribedAt' => now()->toIso8601String(), 'paidUntil' => null, 'trialEndsAt' => null])->save();   // by arrangement: it never expires
        $this->api('POST', 'platform/organizations/org_test/extend-paid', ['days' => 5])->assertStatus(409);
    }

    public function test_extension_lengths_are_bounded(): void
    {
        $this->w->organization->forceFill(['plan' => 'growth'] + $this->trialing(5))->save();

        foreach ([0, -3, 366, 'ten', null] as $days) {
            $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => $days])->assertStatus(422);
        }
        $this->api('POST', 'platform/organizations/org_test/restore', ['extendDays' => 400])->assertStatus(422);
    }

    public function test_the_operator_can_put_a_customer_on_a_plan_by_arrangement_a_trial_or_just_a_plan(): void
    {
        $this->customer('org_a', 'Arranged Co', $this->trialing(2));

        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'scale', 'mode' => 'paid'])->assertOk();
        $org = $this->org('org_a');
        $this->assertSame(['scale', 'subscribed', null], [$org->plan, $org->planState(), $org->paidUntil]);

        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'starter', 'mode' => 'trial', 'days' => 21])->assertOk();
        $this->assertSame(['starter', 'trialing', 21], [$this->org('org_a')->plan, $this->org('org_a')->planState(), $this->org('org_a')->trialDaysLeft()]);

        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'growth', 'mode' => 'plan'])->assertOk();
        $this->assertSame(['growth', 'trialing'], [$this->org('org_a')->plan, $this->org('org_a')->planState()], 'only the plan changed');
        $this->assertSame(3, PlatformAction::query()->where('action', 'set-plan')->count());
    }

    public function test_setting_a_plan_is_checked(): void
    {
        $this->customer('org_a', 'Arranged Co', $this->trialing(2));

        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'platinum', 'mode' => 'plan'])->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'growth', 'mode' => 'forever'])->assertStatus(422)->assertJsonValidationErrors('mode');
        $this->api('PUT', 'platform/organizations/org_a/plan', ['plan' => 'growth', 'mode' => 'trial'])->assertStatus(422)->assertJsonValidationErrors('days');
        $this->assertSame('growth', $this->org('org_a')->plan);
    }

    public function test_a_customer_paying_by_card_keeps_its_plan_tied_to_its_subscription(): void
    {
        $this->subscription($this->w->organization, 'growth');

        $this->api('PUT', 'platform/organizations/org_test/plan', ['plan' => 'starter', 'mode' => 'plan'])->assertStatus(409);
        $this->assertSame('enterprise', $this->org()->plan);
    }

    // ---- the log ---------------------------------------------------------------------------------------------------

    public function test_the_activity_log_lists_what_operators_did_newest_first_across_customers(): void
    {
        $this->customer('org_a', 'Other Co');
        $this->api('POST', 'platform/organizations/org_test/suspend', ['note' => 'Review one'])->assertOk();
        $this->later(5);
        $this->api('POST', 'platform/organizations/org_a/suspend', ['note' => 'Review two'])->assertOk();

        $log = $this->api('GET', 'platform/activity')->assertOk()->json('data');

        $this->assertSame(['org_a', 'org_test'], array_column($log, 'organizationId'));
        $this->assertSame(['Ola Operator', 'suspend', 'Other Co'], [$log[0]['operatorName'], $log[0]['action'], $log[0]['organizationName']]);
    }

    private function later(int $minutes): void
    {
        World::freezeAt(now()->addMinutes($minutes)->toDateTimeString());
    }

    public function test_the_log_keeps_the_customers_name_as_it_was_and_each_customer_sees_only_its_own_entries_in_its_detail(): void
    {
        $this->customer('org_a', 'Other Co');
        $this->w->organization->forceFill($this->trialing(2))->save();
        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 3])->assertOk();
        $this->api('POST', 'platform/organizations/org_a/suspend', ['note' => 'Only them'])->assertOk();

        $detail = $this->api('GET', 'platform/organizations/org_test')->json('data.actions');

        $this->assertSame(['extend-trial'], array_column($detail, 'action'));
        $this->org('org_a')->update(['name' => 'Renamed Co']);
        $this->assertSame('Other Co', PlatformAction::query()->where('organizationId', 'org_a')->value('organizationName'));
    }

    public function test_a_customer_can_never_read_the_operators_log(): void
    {
        $this->w->organization->forceFill($this->trialing(2))->save();
        $this->api('POST', 'platform/organizations/org_test/extend-trial', ['days' => 3]);

        foreach (['/api/v1/audit', '/api/v1/bootstrap'] as $url) {
            $body = $this->as($this->w->admin)->getJson($url)->getContent();
            $this->assertStringNotContainsString('Ola Operator', $body, $url);
            $this->assertStringNotContainsString('ola@platform.test', $body, $url);
        }
    }

    // ---- the operator account itself ------------------------------------------------------------------------------

    public function test_the_command_creates_an_operator_with_no_customer_a_verified_address_and_a_hashed_password(): void
    {
        $this->artisan('pms:make-operator', ['email' => 'New.Op@Platform.test', '--name' => 'Nia Ops', '--password' => 'a-very-long-passphrase'])->expectsOutputToContain('Created operator new.op@platform.test')->assertSuccessful();

        $op = User::withoutGlobalScopes()->where('email', 'new.op@platform.test')->firstOrFail();
        $this->assertSame(['operator', null, true, 'active'], [$op->role, $op->organizationId, $op->hasVerifiedEmail(), $op->status]);
        $this->assertTrue($op->isPlatformOperator());
        $this->assertNotSame('a-very-long-passphrase', DB::table('users')->where('id', $op->id)->value('password'));
        $this->postJson('/api/v1/auth/login', ['email' => 'new.op@platform.test', 'password' => 'a-very-long-passphrase'])->assertOk();
        $this->assertSame('Created operator new.op@platform.test', PlatformAction::query()->where('action', 'operator-access')->value('summary'));
    }

    public function test_the_command_refuses_weak_or_missing_details_and_an_address_that_belongs_to_a_customer(): void
    {
        $this->artisan('pms:make-operator', ['email' => 'x@platform.test', '--name' => 'X', '--password' => 'short'])->assertFailed();
        $this->artisan('pms:make-operator', ['email' => 'x@platform.test', '--password' => 'a-very-long-passphrase', '--no-interaction' => true])->assertFailed();
        $this->artisan('pms:make-operator', ['email' => 'not-an-email'])->expectsOutputToContain('not a valid email')->assertFailed();
        $this->artisan('pms:make-operator', ['email' => $this->w->admin->email, '--name' => 'Admin', '--password' => 'a-very-long-passphrase'])
            ->expectsOutputToContain('belongs to a customer\'s account')->assertFailed();

        $this->assertSame('admin', $this->w->admin->fresh()->role, 'and nobody was turned into an operator');
        $this->assertNull(User::withoutGlobalScopes()->where('email', 'x@platform.test')->first());
    }

    public function test_revoking_an_operator_deactivates_the_account_and_signs_it_out_everywhere(): void
    {
        $token = $this->operator->createToken('t')->plainTextToken;

        $this->artisan('pms:make-operator', ['email' => 'ola@platform.test', '--revoke' => true])->assertSuccessful();

        $this->assertSame('inactive', $this->operator->fresh()->status);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->operator->id)->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'ola@platform.test', 'password' => 'password'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/platform/overview')->assertUnauthorized();
    }

    public function test_an_account_that_is_not_an_operator_cannot_be_revoked_as_one_and_a_revoked_one_can_be_restored(): void
    {
        $this->artisan('pms:make-operator', ['email' => $this->w->admin->email, '--revoke' => true])->assertFailed();
        $this->artisan('pms:make-operator', ['email' => 'nobody@platform.test', '--revoke' => true])->assertFailed();

        $this->artisan('pms:make-operator', ['email' => 'ola@platform.test', '--revoke' => true])->assertSuccessful();
        $this->artisan('pms:make-operator', ['email' => 'ola@platform.test', '--password' => 'a-brand-new-passphrase'])->expectsOutputToContain('is an operator again')->assertSuccessful();

        $this->assertSame('active', $this->operator->fresh()->status);
        $this->postJson('/api/v1/auth/login', ['email' => 'ola@platform.test', 'password' => 'a-brand-new-passphrase'])->assertOk();
    }
}

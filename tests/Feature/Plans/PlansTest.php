<?php

namespace Tests\Feature\Plans;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Services\PlanService;
use App\Support\Modules;
use App\Support\Plans;
use App\Support\Tenancy;
use Illuminate\Testing\TestResponse;
use Tests\PmsTestCase;
use Tests\Support\World;

/** Plans decide how many units an organization may hold and which modules it has; a new one starts on a trial. */
class PlansTest extends PmsTestCase
{
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();

        $this->super = World::user('superadmin', 'boss@pms.test');
    }

    /** Put the fixture organization on a plan, as the operator would. */
    private function plan(string $plan, string $state = 'subscribed', int $trialDays = 14): void
    {
        $this->w->organization->forceFill(match ($state) {
            'subscribed' => ['plan' => $plan, 'subscribedAt' => now()->toIso8601String(), 'trialEndsAt' => null],
            'trialing' => ['plan' => $plan, 'subscribedAt' => null, 'trialEndsAt' => now()->addDays($trialDays)->toIso8601String()],
            'expired' => ['plan' => $plan, 'subscribedAt' => null, 'trialEndsAt' => now()->subDay()->toIso8601String()],
        })->save();
    }

    private function addUnits(int $n): void
    {
        foreach (range(1, $n) as $i) {
            Unit::query()->create(['id' => 'extra_'.uniqid().$i, 'propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => "X{$i}", 'status' => 'available']);
        }
    }

    private function newUnit(string $code = 'NEW'): TestResponse
    {
        return $this->as($this->super)->postJson('/api/v1/units', ['propertyId' => 'prop_a', 'buildingId' => 'bld_a', 'code' => $code, 'type' => '1-Bedroom', 'status' => 'available', 'rent' => 100_000]);
    }

    // ---- the catalogue ------------------------------------------------------------------------------------------

    public function test_the_catalogue_lists_every_plan_with_its_cap_price_and_modules(): void
    {
        $res = $this->getJson('/api/v1/plans')->assertOk();

        $this->assertSame(['starter', 'growth', 'scale', 'enterprise'], collect($res->json('data.plans'))->pluck('key')->all());
        $this->assertSame(14, $res->json('data.trialDays'));
        $starter = $res->json('data.plans.0');
        $this->assertSame([10, 10_000, 'NGN', true], [$starter['units'], $starter['price'], $starter['currency'], $starter['selectable']]);
        $this->assertNotContains('reports', $starter['modules']);
        $enterprise = collect($res->json('data.plans'))->firstWhere('key', 'enterprise');
        $this->assertNull($enterprise['units']);
        $this->assertFalse($enterprise['selectable'], 'Enterprise is by arrangement');
        $this->assertSame(Modules::keys(), $enterprise['modules']);
    }

    public function test_the_catalogue_needs_no_login(): void
    {
        $this->getJson('/api/v1/plans')->assertOk();
    }

    // ---- states -----------------------------------------------------------------------------------------------

    public function test_an_organization_is_trialing_subscribed_or_expired(): void
    {
        $org = $this->w->organization;

        $this->plan('growth', 'trialing');
        $this->assertSame('trialing', $org->fresh()->planState());

        $this->plan('growth', 'expired');
        $this->assertSame('expired', $org->fresh()->planState());
        $this->assertNull($org->fresh()->trialDaysLeft());

        $this->plan('growth', 'subscribed');
        $this->assertSame('subscribed', $org->fresh()->planState());

        $org->forceFill(['plan' => null, 'subscribedAt' => now()->toIso8601String()])->save();
        $this->assertSame('expired', $org->fresh()->planState(), 'a subscription to no plan at all is no plan');
    }

    public function test_the_summary_tells_a_ended_trial_from_a_cancelled_subscription_or_no_plan(): void
    {
        $this->plan('growth', 'expired');
        $this->assertTrue($this->as($this->super)->getJson('/api/v1/billing')->json('data.current.trialEnded'));

        $this->plan('growth', 'trialing');
        $this->assertFalse($this->as($this->super)->getJson('/api/v1/billing')->json('data.current.trialEnded'), 'still running');

        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'trialEndsAt' => null, 'paidUntil' => null])->save();
        $cancelled = $this->as($this->super)->getJson('/api/v1/billing')->json('data.current');
        $this->assertSame(['expired', false], [$cancelled['state'], $cancelled['trialEnded']]);
    }

    public function test_trial_days_left_counts_whole_days_rounding_up(): void
    {
        World::freezeAt('2026-12-01 09:00:00');
        $this->w->organization->forceFill(['plan' => 'growth', 'subscribedAt' => null, 'trialEndsAt' => '2026-12-04T10:00:00+00:00'])->save();

        $this->assertSame(4, $this->w->organization->fresh()->trialDaysLeft(), '3 days and an hour is 4');

        World::freezeAt('2026-12-04 09:59:00');
        $this->assertSame(1, $this->w->organization->fresh()->trialDaysLeft());

        World::freezeAt('2026-12-04 10:01:00');
        $this->assertSame('expired', $this->w->organization->fresh()->planState());
    }

    // ---- sign-up starts a trial -------------------------------------------------------------------------------

    public function test_a_new_customer_starts_on_a_trial_of_the_trial_plan_for_the_configured_days(): void
    {
        World::freezeAt('2026-12-01 09:00:00');
        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Tia', 'email' => 'tia@trial.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'organizationName' => 'Trial Co'])->assertCreated();

        $org = Organization::query()->findOrFail(User::withoutGlobalScopes()->findOrFail($res->json('data.user.id'))->organizationId);

        $this->assertSame('growth', $org->plan);
        $this->assertSame('trialing', $org->planState());
        $this->assertSame(14, $org->trialDaysLeft());
        $this->assertNull($org->subscribedAt);

        $summary = $this->withToken($res->json('data.token'))->getJson('/api/v1/bootstrap')->assertOk()->json('data.plan');
        $this->assertSame(['growth', 'trialing', 14, 0, 50], [$summary['plan'], $summary['state'], $summary['trialDaysLeft'], $summary['units']['used'], $summary['units']['limit']]);
    }

    public function test_the_trial_length_and_plan_come_from_the_config(): void
    {
        config(['plans.trial' => ['days' => 30, 'plan' => 'starter']]);

        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Tia', 'email' => 'tia@trial.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'organizationName' => 'Longer Co'])->assertCreated();
        $org = Organization::query()->findOrFail(User::withoutGlobalScopes()->findOrFail($res->json('data.user.id'))->organizationId);

        $this->assertSame(['starter', 30], [$org->plan, $org->trialDaysLeft()]);
    }

    // ---- unit limits ------------------------------------------------------------------------------------------

    public function test_units_can_be_added_up_to_the_plans_cap_and_no_further(): void
    {
        $this->plan('starter');                                           // 10 units; the fixture holds 2
        $this->addUnits(7);                                               // 9

        $this->newUnit('TEN')->assertCreated();                           // the 10th
        $this->newUnit('ELEVEN')->assertStatus(402)->assertJsonPath('message', 'Your Starter plan allows 10 units and you have 10. Upgrade your plan to add more.');

        $this->assertSame(10, Unit::query()->count());
    }

    public function test_removing_a_unit_makes_room_for_another(): void
    {
        $this->plan('starter');
        $this->addUnits(8);
        $this->newUnit('A')->assertStatus(402);

        $spare = Unit::query()->where('id', 'like', 'extra_%')->value('id');
        $this->as($this->super)->deleteJson("/api/v1/units/{$spare}")->assertSuccessful();
        $this->newUnit('B')->assertCreated();
    }

    public function test_enterprise_has_no_cap(): void
    {
        $this->plan('enterprise');
        $this->addUnits(300);

        $this->newUnit('MANY')->assertCreated();
    }

    public function test_a_bigger_plan_raises_the_cap(): void
    {
        $this->plan('starter');
        $this->addUnits(8);
        $this->newUnit('A')->assertStatus(402);

        $this->plan('growth');

        $this->newUnit('A')->assertCreated();
    }

    public function test_the_cap_counts_only_this_organizations_units(): void
    {
        $this->plan('starter');
        $other = World::organization('org_big', 'Big Estates');
        app(Tenancy::class)->run($other, function () {
            foreach (range(1, 40) as $i) {
                Unit::query()->create(['id' => "big_{$i}", 'code' => "B{$i}", 'status' => 'available']);
            }
        });

        $this->newUnit('MINE')->assertCreated();
        $this->assertSame(3, Unit::query()->count());
    }

    public function test_an_expired_trial_cannot_add_units_but_can_still_read_and_change_what_it_has(): void
    {
        $this->plan('growth', 'expired');

        $this->newUnit('LATE')->assertStatus(402)->assertJsonPath('message', 'Your free trial has ended. Choose a plan to add more units.');

        $this->as($this->super)->getJson('/api/v1/units')->assertOk();
        $this->as($this->super)->patchJson('/api/v1/units/unit_a', ['rent' => 1_200_000])->assertOk();
    }

    public function test_an_organization_with_no_plan_is_asked_to_choose_one(): void
    {
        $this->w->organization->forceFill(['plan' => null, 'subscribedAt' => null, 'trialEndsAt' => null])->save();

        $this->newUnit()->assertStatus(402)->assertJsonPath('message', 'Choose a plan to add units.');
    }

    public function test_a_running_trial_works_like_its_plan(): void
    {
        $this->plan('starter', 'trialing');
        $this->addUnits(7);                                               // 9 with the fixture's two

        $this->newUnit('TEN')->assertCreated();
        $this->newUnit('ELEVEN')->assertStatus(402);
    }

    // ---- modules follow the plan -----------------------------------------------------------------------------

    public function test_a_module_the_plan_does_not_include_is_off_whatever_the_switch_says(): void
    {
        $this->plan('starter');

        $modules = new Modules;
        $this->assertFalse($modules->enabled('reports'));
        $this->assertFalse($modules->enabled('auto-debit'));
        $this->assertFalse($modules->enabled('payouts'));
        $this->assertTrue($modules->enabled('maintenance'));

        $this->as($this->super)->getJson('/api/v1/reports/collections')->assertStatus(403);
    }

    public function test_the_modules_screen_says_what_the_plan_includes_and_what_would_unlock_the_rest(): void
    {
        $this->plan('starter');

        $rows = collect($this->as($this->super)->getJson('/api/v1/modules')->assertOk()->json('data'))->keyBy('key');

        $this->assertTrue($rows['maintenance']['included']);
        $this->assertFalse($rows['reports']['included']);
        $this->assertFalse($rows['reports']['enabled']);
        $this->assertSame('Growth', $rows['reports']['includedIn']);
    }

    public function test_switching_on_a_module_the_plan_lacks_is_refused_with_the_plan_that_has_it(): void
    {
        $this->plan('starter');

        $this->as($this->super)->putJson('/api/v1/modules/reports', ['enabled' => true])
            ->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->assertSame([], $this->w->organization->fresh()->modules['disabled']);
    }

    public function test_a_module_the_plan_lacks_can_still_be_switched_off(): void
    {
        $this->plan('starter');

        $this->as($this->super)->putJson('/api/v1/modules/reports', ['enabled' => false])->assertOk();
    }

    public function test_upgrading_brings_the_modules_back_without_touching_the_switches(): void
    {
        $this->plan('starter');
        $this->assertFalse((new Modules)->enabled('reports'));

        $this->plan('growth');

        $this->assertTrue((new Modules)->enabled('reports'));
    }

    public function test_a_module_the_plan_lacks_pauses_its_scheduled_work(): void
    {
        $this->plan('starter');
        $this->w->organization->update(['modules' => ['disabled' => []]]);

        $this->artisan('pms:auto-debit')->expectsOutputToContain('turned off')->assertSuccessful();
    }

    // ---- choosing a plan ---------------------------------------------------------------------------------------

    public function test_the_plan_screen_shows_the_plan_usage_and_catalogue_to_administrators_only(): void
    {
        $this->plan('growth', 'trialing', 9);

        $res = $this->as($this->super)->getJson('/api/v1/billing')->assertOk();
        $this->assertSame(['growth', 'Growth', 'trialing', 9, 2, 50, true], [
            $res->json('data.current.plan'), $res->json('data.current.name'), $res->json('data.current.state'), $res->json('data.current.trialDaysLeft'),
            $res->json('data.current.units.used'), $res->json('data.current.units.limit'), $res->json('data.current.canChoose'),
        ]);
        $this->assertCount(4, $res->json('data.plans'));

        $this->as($this->w->admin)->getJson('/api/v1/billing')->assertOk();
        foreach (['ownerA', 'managerA', 'financeA', 'tenantUser'] as $who) {
            $this->as($this->w->{$who})->getJson('/api/v1/billing')->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/billing')->assertUnauthorized();
    }

    public function test_only_administrators_are_sent_the_plan_in_the_bootstrap(): void
    {
        $this->assertNotNull($this->as($this->super)->getJson('/api/v1/bootstrap')->json('data.plan'));
        $this->assertNull($this->as($this->w->tenantUser)->getJson('/api/v1/bootstrap')->json('data.plan'));
        $this->assertNull($this->as($this->w->ownerA)->getJson('/api/v1/bootstrap')->json('data.plan'));
    }

    public function test_the_superadmin_can_choose_a_plan_during_the_trial_and_it_is_recorded(): void
    {
        $this->plan('growth', 'trialing');

        $res = $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'starter'])->assertOk();

        $this->assertSame('starter', $res->json('data.current.plan'));
        $this->assertSame('starter', $this->w->organization->fresh()->plan);
        $this->assertSame('trialing', $this->w->organization->fresh()->planState(), 'choosing a plan does not end the trial');
        $this->assertSame('Changed plan from Growth to Starter', AuditLog::query()->where('entity', 'Organization')->value('summary'));
    }

    public function test_only_the_superadmin_can_choose(): void
    {
        $this->plan('growth', 'trialing');

        foreach (['admin', 'ownerA', 'financeA'] as $who) {
            $this->as($this->w->{$who})->putJson('/api/v1/billing/plan', ['plan' => 'starter'])->assertForbidden();
        }
        $this->assertSame('growth', $this->w->organization->fresh()->plan);
    }

    public function test_a_plan_with_fewer_units_than_you_hold_cannot_be_chosen(): void
    {
        $this->plan('growth', 'trialing');
        $this->addUnits(10);                                              // 12 units, starter allows 10

        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'starter'])
            ->assertStatus(422)->assertJsonPath('errors.plan.0', 'You have 12 units, more than Starter allows (10). Remove some or choose a larger plan.');
        $this->assertSame('growth', $this->w->organization->fresh()->plan);
    }

    public function test_enterprise_and_unknown_plans_cannot_be_chosen_here(): void
    {
        $this->plan('growth', 'trialing');

        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'enterprise'])->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'platinum'])->assertStatus(422)->assertJsonValidationErrors('plan');
        $this->as($this->super)->putJson('/api/v1/billing/plan', [])->assertStatus(422);
    }

    public function test_once_the_trial_has_ended_or_the_account_is_subscribed_the_button_no_longer_works(): void
    {
        $this->plan('growth', 'expired');
        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'starter'])->assertStatus(402);

        $this->plan('growth', 'subscribed');
        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'starter'])->assertStatus(402)->assertJsonPath('message', 'Contact support to change your plan.');
        $this->assertSame('growth', $this->w->organization->fresh()->plan);
    }

    public function test_choosing_a_plan_in_one_organization_changes_no_other(): void
    {
        $this->plan('growth', 'trialing');
        $other = World::organization('org_two', 'Two Estates');
        $other->forceFill(['plan' => 'growth', 'trialEndsAt' => now()->addDays(5)->toIso8601String(), 'subscribedAt' => null])->save();

        $this->as($this->super)->putJson('/api/v1/billing/plan', ['plan' => 'starter'])->assertOk();

        $this->assertSame('growth', $other->fresh()->plan);
    }

    // ---- the operator's command --------------------------------------------------------------------------------

    public function test_the_operator_can_put_an_organization_on_a_plan_and_mark_it_subscribed(): void
    {
        $this->plan('growth', 'expired');

        $this->artisan('pms:set-plan', ['organization' => 'org_test', 'plan' => 'scale', '--paid' => true])->expectsOutputToContain('Scale plan, subscribed')->assertSuccessful();

        $org = $this->w->organization->fresh();
        $this->assertSame(['scale', 'subscribed', null], [$org->plan, $org->planState(), $org->trialEndsAt]);
        $this->assertStringContainsString('from the command line', AuditLog::query()->where('entity', 'Organization')->value('summary'));
    }

    public function test_the_operator_can_restart_a_trial_by_slug(): void
    {
        $this->plan('growth', 'expired');

        $this->artisan('pms:set-plan', ['organization' => 'test-organization', 'plan' => 'growth', '--trial-days' => 7])->assertSuccessful();

        $this->assertSame(['trialing', 7], [$this->w->organization->fresh()->planState(), $this->w->organization->fresh()->trialDaysLeft()]);
    }

    public function test_the_command_refuses_nonsense(): void
    {
        $this->artisan('pms:set-plan', ['organization' => 'org_test', 'plan' => 'platinum'])->expectsOutputToContain('There is no plan')->assertFailed();
        $this->artisan('pms:set-plan', ['organization' => 'nobody', 'plan' => 'growth'])->expectsOutputToContain('There is no organization')->assertFailed();
        $this->artisan('pms:set-plan', ['organization' => 'org_test', 'plan' => 'growth', '--paid' => true, '--trial-days' => 3])->assertFailed();
        $this->artisan('pms:set-plan', ['organization' => 'org_test', 'plan' => 'growth', '--trial-days' => 0])->assertFailed();
    }

    // ---- the plan service on its own ---------------------------------------------------------------------------

    public function test_the_summary_reads_the_stored_row_not_a_stale_copy(): void
    {
        $this->plan('starter');
        $service = app(PlanService::class);
        $this->assertSame('starter', $service->summary()['plan']);

        Organization::query()->whereKey('org_test')->update(['plan' => 'scale']);       // another process upgrades it

        $this->assertSame(['scale', 200], [$service->summary()['plan'], $service->summary()['units']['limit']]);
    }

    public function test_the_catalogue_helpers_agree_with_the_config(): void
    {
        $this->assertSame(10, Plans::unitLimit('starter'));
        $this->assertNull(Plans::unitLimit('enterprise'));
        $this->assertNull(Plans::unitLimit('nonsense'));
        $this->assertSame('Starter', Plans::cheapestWith('maintenance') ? Plans::name(Plans::cheapestWith('maintenance')) : null);
        $this->assertSame('Growth', Plans::name(Plans::cheapestWith('reports')));
        $this->assertSame([], Plans::modules(null));
    }
}

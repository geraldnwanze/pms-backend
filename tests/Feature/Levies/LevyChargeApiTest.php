<?php

namespace Tests\Feature\Levies;

use App\Models\Invoice;
use App\Models\LevyCharge;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\LevyBillingService;
use App\Support\Modules;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Tests\PmsTestCase;
use Tests\Support\World;

/** The levy charge resource: who may manage charges, what each kind must carry, the preview, and naming a unit's payer. */
class LevyChargeApiTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
    }

    private function body(array $over = []): array
    {
        return $over + ['propertyId' => 'prop_a', 'name' => 'Service charge', 'basis' => 'flat', 'amount' => 120_000, 'cycle' => 'annual', 'startDate' => '2026-01-01'];
    }

    private function make(array $over = []): LevyCharge
    {
        return LevyCharge::query()->create($over + ['id' => 'chg_'.uniqid()] + $this->body() + ['active' => true, 'replacesServiceCharge' => false]);
    }

    public function test_a_charge_is_created_with_what_its_kind_needs_and_nothing_else(): void
    {
        $flat = $this->as($this->w->managerA)->postJson('/api/v1/levy-charges', $this->body(['typeRates' => ['Studio' => 5]]))->assertCreated()->json('data');
        $this->assertSame(120_000, $flat['amount']);
        $this->assertNull($flat['typeRates'], 'a flat charge ignores unit-type rates');
        $this->assertTrue($flat['active']);
        $this->assertFalse($flat['replacesServiceCharge']);

        $byType = $this->as($this->w->managerA)->postJson('/api/v1/levy-charges', $this->body(['basis' => 'by-type', 'amount' => 999, 'typeRates' => ['Studio' => 50_000, '2-Bedroom Flat' => 0]]))->assertCreated()->json('data');
        $this->assertNull($byType['amount']);
        $this->assertSame(['Studio' => 50_000], $byType['typeRates'], 'a type with no amount is dropped');

        $own = $this->as($this->w->managerA)->postJson('/api/v1/levy-charges', $this->body(['basis' => 'unit-figure', 'amount' => 5, 'replacesServiceCharge' => false]))->assertCreated()->json('data');
        $this->assertNull($own['amount']);
        $this->assertTrue($own['replacesServiceCharge'], 'billing each unit\'s own service charge takes the figure over from rent, always');
    }

    public function test_a_charge_that_lacks_what_its_kind_needs_is_refused(): void
    {
        $post = fn (array $over) => $this->as($this->w->managerA)->postJson('/api/v1/levy-charges', $this->body($over));

        $post(['amount' => null])->assertStatus(422);
        $post(['basis' => 'budget', 'amount' => null])->assertStatus(422);
        $post(['basis' => 'per-sqm', 'amount' => 0])->assertStatus(422);
        $post(['basis' => 'by-type', 'amount' => null, 'typeRates' => []])->assertStatus(422);
        $post(['basis' => 'by-type', 'amount' => null, 'typeRates' => ['Studio' => 0]])->assertStatus(422);
        $post(['basis' => 'nonsense'])->assertStatus(422);
        $post(['cycle' => 'custom'])->assertStatus(422);
        $post(['name' => ''])->assertStatus(422);
        $post(['endDate' => '2025-12-31'])->assertStatus(422);
        $this->assertSame(0, LevyCharge::query()->count());
    }

    public function test_only_people_who_run_the_property_can_manage_its_charges(): void
    {
        $post = fn ($user, $property = 'prop_a') => $this->as($user)->postJson('/api/v1/levy-charges', $this->body(['propertyId' => $property]));

        $post($this->w->managerA)->assertCreated();
        $post($this->w->financeA)->assertCreated();
        $post($this->w->admin, 'prop_b')->assertCreated();
        $post($this->w->managerA, 'prop_b')->assertForbidden();        // not their property
        $post($this->w->ownerA)->assertForbidden();                    // owners read charges, they do not set them
        $post($this->w->tenantUser)->assertForbidden();
        $post($this->w->stranger)->assertForbidden();
    }

    public function test_charges_are_read_only_to_owners_and_invisible_to_tenants_and_other_properties(): void
    {
        $mine = $this->make();
        $theirs = $this->make(['propertyId' => 'prop_b']);

        $seen = fn ($user) => $this->as($user)->getJson('/api/v1/levy-charges')->assertOk()->json('data.*.id');
        $this->assertSame([$mine->id], $seen($this->w->ownerA));
        $this->assertSame([$mine->id], $seen($this->w->managerA));
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], $seen($this->w->admin));
        $this->as($this->w->tenantUser)->getJson('/api/v1/levy-charges')->assertForbidden();
        $this->as($this->w->managerA)->getJson("/api/v1/levy-charges/{$theirs->id}")->assertForbidden();
    }

    public function test_a_charge_can_be_changed_but_never_moved_to_another_property(): void
    {
        $charge = $this->make();

        $this->as($this->w->managerA)->putJson("/api/v1/levy-charges/{$charge->id}", ['name' => 'Estate dues', 'amount' => 240_000])->assertOk();
        $this->assertSame(240_000, $charge->fresh()->amount);

        $this->as($this->w->admin)->putJson("/api/v1/levy-charges/{$charge->id}", ['propertyId' => 'prop_b'])->assertStatus(422);
        $this->assertSame('prop_a', $charge->fresh()->propertyId);

        $this->as($this->w->managerA)->putJson("/api/v1/levy-charges/{$charge->id}", ['basis' => 'budget', 'amount' => null])->assertStatus(422);
        $this->assertSame('flat', $charge->fresh()->basis, 'a change that leaves the charge without what it needs is refused whole');
    }

    public function test_a_charge_with_invoices_cannot_be_deleted_but_one_without_can(): void
    {
        $billed = $this->make();
        app(LevyBillingService::class)->run();
        $this->assertSame(1, Invoice::query()->where('chargeId', $billed->id)->count());

        $this->as($this->w->admin)->deleteJson("/api/v1/levy-charges/{$billed->id}")->assertStatus(422);
        $this->assertNotNull(LevyCharge::query()->find($billed->id));

        $unused = $this->make(['propertyId' => 'prop_b']);
        $this->as($this->w->admin)->deleteJson("/api/v1/levy-charges/{$unused->id}")->assertSuccessful();
        $this->assertNull(LevyCharge::query()->find($unused->id));
    }

    public function test_the_preview_shows_each_units_amount_and_payer_without_billing_anyone(): void
    {
        $charge = $this->make(['cycle' => 'monthly', 'startDate' => '2026-11-01', 'amount' => 1_200_000]);
        $this->w->tenant;                                              // Ada rents unit_a
        Unit::query()->create(['id' => 'unit_empty', 'buildingId' => 'bld_a', 'propertyId' => 'prop_a', 'code' => 'EMPTY', 'type' => 'Flat', 'status' => 'available']);
        Unit::query()->create(['id' => 'unit_ex', 'buildingId' => 'bld_a', 'propertyId' => 'prop_a', 'code' => 'EX', 'type' => 'Flat', 'status' => 'available', 'levyExempt' => true]);

        $out = $this->as($this->w->managerA)->getJson("/api/v1/levy-charges/{$charge->id}/preview")->assertOk()->json('data');

        $this->assertSame(['start' => '2026-11-01', 'end' => '2026-11-30'], $out['period']);
        $rows = collect($out['units'])->keyBy('unitId');
        $this->assertEquals(['id' => 'ten_ada', 'name' => 'Ada Obi'], $rows['unit_a']['payer']);
        $this->assertSame(100_000, $rows['unit_a']['amount']);
        $this->assertSame('no payer', $rows['unit_empty']['problem']);
        $this->assertSame('exempt', $rows['unit_ex']['problem']);
        $this->assertSame(['billable' => 1, 'unbillable' => 1, 'amount' => 100_000], $out['totals']);
        $this->assertSame(0, Invoice::query()->count(), 'looking is not billing');
    }

    public function test_the_preview_follows_the_same_access_and_module_rules(): void
    {
        $theirs = $this->make(['propertyId' => 'prop_b']);
        $this->as($this->w->managerA)->getJson("/api/v1/levy-charges/{$theirs->id}/preview")->assertForbidden();
        $this->as($this->w->tenantUser)->getJson("/api/v1/levy-charges/{$theirs->id}/preview")->assertForbidden();

        app(Modules::class)->set('levies', false);
        $mine = $this->make();
        $this->as($this->w->admin)->getJson("/api/v1/levy-charges/{$mine->id}/preview")->assertForbidden()->assertJsonPath('module', 'levies');
        $this->as($this->w->admin)->getJson('/api/v1/levy-charges')->assertForbidden();
    }

    public function test_a_unit_can_name_a_payer_only_from_this_organizations_own_people(): void
    {
        $this->as($this->w->managerA)->putJson('/api/v1/units/unit_a', ['levyPayerId' => 'ten_bee'])->assertOk();
        $this->assertSame('ten_bee', Unit::query()->find('unit_a')->levyPayerId);

        $this->as($this->w->managerA)->putJson('/api/v1/units/unit_a', ['levyPayerId' => 'ten_nobody'])->assertStatus(422);

        $elsewhere = World::organization('org_b', 'Other Estates');
        app(Tenancy::class)->run($elsewhere, fn () => Tenant::query()->create(['id' => 'ten_foreign', 'name' => 'Foreign', 'email' => 'f@o.test', 'phone' => '1']));
        $this->as($this->w->managerA)->putJson('/api/v1/units/unit_a', ['levyPayerId' => 'ten_foreign'])->assertStatus(422);
        $this->assertSame('ten_bee', Unit::query()->find('unit_a')->levyPayerId, 'another customer\'s person can never be billed here');

        $this->as($this->w->managerA)->putJson('/api/v1/units/unit_a', ['levyPayerId' => null, 'levyExempt' => true])->assertOk();
        $unit = Unit::query()->find('unit_a');
        $this->assertNull($unit->levyPayerId);
        $this->assertTrue($unit->levyExempt);
    }

    public function test_a_starter_plan_customer_has_no_levies_and_a_growth_one_does(): void
    {
        $this->w->organization->update(['plan' => 'starter']);
        $this->as($this->w->admin)->getJson('/api/v1/levy-charges')->assertForbidden()->assertJsonPath('module', 'levies');

        $this->w->organization->update(['plan' => 'growth']);
        app()->forgetInstance(Modules::class);                         // a request reads the plan afresh; this process remembered 'starter'
        $this->as($this->w->admin)->getJson('/api/v1/levy-charges')->assertOk();
    }
}

<?php

namespace Tests\Feature\Levies;

use App\Models\Building;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\LevyCharge;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\Unit;
use App\Services\InvoiceGenerationService;
use App\Services\LateFeeService;
use App\Services\LevyBillingService;
use App\Services\SettingsService;
use App\Support\Modules;
use App\Support\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Tests\PmsTestCase;
use Tests\Support\World;

/**
 * Levies: recurring estate charges billed to each unit's payer, apart from rent. Today is 20 Nov 2026 throughout, so a monthly
 * charge that started on 1 Nov has two periods in view (November under way, December within the two-week window).
 */
class LevyBillingTest extends PmsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        Invoice::query()->delete();
    }

    private function charge(array $over = []): LevyCharge
    {
        return LevyCharge::query()->create($over + [
            'id' => 'chg_'.uniqid(), 'propertyId' => 'prop_a', 'name' => 'Service charge', 'basis' => 'flat', 'amount' => 120_000,
            'cycle' => 'annual', 'startDate' => '2026-01-01', 'active' => true, 'replacesServiceCharge' => false,
        ]);
    }

    private function unit(string $id, array $over = []): Unit
    {
        return Unit::query()->create($over + [
            'id' => $id, 'buildingId' => 'bld_a', 'propertyId' => 'prop_a', 'code' => strtoupper($id), 'type' => '2-Bedroom Flat',
            'floor' => 1, 'status' => 'available', 'sizeSqm' => 100,
        ]);
    }

    private function bill(bool $dry = false): array
    {
        return app(LevyBillingService::class)->run($dry);
    }

    private function levies()
    {
        return Invoice::query()->where('kind', 'levy')->orderBy('periodStart')->orderBy('unitId');
    }

    public function test_a_charge_bills_each_leased_unit_to_its_tenant_without_a_lease_on_the_invoice(): void
    {
        $charge = $this->charge();

        $out = $this->bill();

        $this->assertSame(1, $out['created']);
        $invoice = $this->levies()->sole();
        $this->assertSame('unit_a', $invoice->unitId);
        $this->assertSame('ten_ada', $invoice->tenantId);
        $this->assertNull($invoice->leaseId);
        $this->assertSame($charge->id, $invoice->chargeId);
        $this->assertSame(120_000, $invoice->total);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame('2026-11-20', $invoice->dueDate);
        $this->assertSame('levy', $invoice->lineItems[0]['type']);
        $this->assertStringContainsString('Service charge', $invoice->lineItems[0]['description']);
        $this->assertSame(0, Invoice::query()->where('unitId', 'unit_b')->count(), 'another property is not touched');
    }

    public function test_a_monthly_charge_bills_the_period_under_way_and_the_next_one_inside_the_window(): void
    {
        $this->charge(['cycle' => 'monthly', 'startDate' => '2026-11-01', 'amount' => 1_200_000]);

        $this->bill();

        $rows = $this->levies()->get();
        $this->assertSame(['2026-11-01', '2026-12-01'], $rows->pluck('periodStart')->all());
        $this->assertSame([100_000, 100_000], $rows->pluck('total')->all());
        $this->assertSame(['2026-11-20', '2026-12-01'], $rows->pluck('dueDate')->all(), 'due on the first day, but never in the past');
    }

    public function test_periods_that_ended_before_today_are_never_back_billed(): void
    {
        $this->charge(['cycle' => 'monthly', 'startDate' => '2026-01-01', 'amount' => 1_200_000]);

        $this->bill();

        $this->assertSame(['2026-11-01', '2026-12-01'], $this->levies()->pluck('periodStart')->all());
    }

    public function test_twelve_monthly_shares_add_up_to_the_annual_figure_to_the_naira(): void
    {
        $period = fn (int $k) => ['index' => $k, 'months' => 1, 'partial' => false, 'fraction' => 1.0];

        $this->assertSame(1_000_003, array_sum(array_map(fn ($k) => InvoiceGenerationService::shareOf(1_000_003, $period($k)), range(0, 11))));
    }

    public function test_running_twice_bills_each_unit_and_period_once(): void
    {
        $this->charge();
        $this->bill();

        $again = $this->bill();

        $this->assertSame(0, $again['created']);
        $this->assertSame(1, $again['skipped']);
        $this->assertSame(1, $this->levies()->count());
    }

    public function test_the_database_itself_refuses_a_second_invoice_for_the_same_charge_unit_and_period(): void
    {
        $this->charge(['id' => 'chg_x']);
        $this->bill();
        $first = $this->levies()->sole();

        $this->expectException(UniqueConstraintViolationException::class);
        Invoice::query()->create(['id' => 'inv_dupe'] + $first->only(['kind', 'chargeId', 'unitId', 'propertyId', 'tenantId', 'periodStart', 'periodEnd', 'total']));
    }

    public function test_a_dry_run_bills_nothing_and_says_what_it_would(): void
    {
        $this->charge();

        $out = $this->bill(dry: true);

        $this->assertSame(1, $out['created']);
        $this->assertSame(0, $this->levies()->count());
        $this->assertStringContainsString('would bill Ada Obi', $out['log'][0]);
    }

    public function test_nothing_is_billed_while_the_module_is_off_or_the_charge_is_switched_off(): void
    {
        $charge = $this->charge();
        app(Modules::class)->set('levies', false);
        $this->assertSame(0, $this->bill()['created']);

        app(Modules::class)->set('levies', true);
        $charge->update(['active' => false]);
        $this->assertSame(0, $this->bill()['created']);

        $charge->update(['active' => true]);
        $this->assertSame(1, $this->bill()['created']);
    }

    public function test_a_unit_with_nobody_to_bill_is_reported_and_left_out_never_billed_to_a_guess(): void
    {
        $this->charge();
        $this->unit('unit_vacant');

        $out = $this->bill();

        $this->assertSame(1, $out['created']);
        $this->assertSame(1, $out['unbillable']);
        $this->assertSame(0, Invoice::query()->where('unitId', 'unit_vacant')->count());
        $this->assertStringContainsString('UNIT_VACANT', $out['log'][0]);
    }

    public function test_an_owner_living_in_a_unit_with_no_lease_is_billed_as_the_named_payer(): void
    {
        $this->charge();
        $this->unit('unit_owner', ['levyPayerId' => 'ten_bee']);

        $this->bill();

        $this->assertSame('ten_bee', Invoice::query()->where('unitId', 'unit_owner')->sole()->tenantId);
    }

    public function test_a_named_payer_takes_the_levy_instead_of_the_tenant_of_the_lease(): void
    {
        $this->charge();
        Unit::query()->whereKey('unit_a')->update(['levyPayerId' => 'ten_bee']);

        $this->bill();

        $this->assertSame('ten_bee', $this->levies()->sole()->tenantId);
    }

    public function test_an_exempt_unit_is_never_levied(): void
    {
        $this->charge();
        Unit::query()->whereKey('unit_a')->update(['levyExempt' => true]);

        $out = $this->bill();

        $this->assertSame(0, $out['created']);
        $this->assertSame(0, $out['unbillable']);
    }

    public function test_per_square_metre_by_type_and_each_units_own_figure_work_out_their_shares(): void
    {
        Unit::query()->whereKey('unit_a')->update(['sizeSqm' => 80, 'serviceCharge' => 60_000]);
        $this->unit('unit_studio', ['type' => 'Studio', 'levyPayerId' => 'ten_bee', 'sizeSqm' => 30]);
        $service = app(LevyBillingService::class);
        $units = Unit::query()->where('propertyId', 'prop_a')->orderBy('id')->get();

        $this->assertSame(['unit_a' => 80_000, 'unit_studio' => 30_000], $service->annuals($this->charge(['basis' => 'per-sqm', 'amount' => 1_000]), $units));
        $this->assertSame(['unit_a' => 90_000, 'unit_studio' => 0], $service->annuals($this->charge(['basis' => 'by-type', 'amount' => null, 'typeRates' => ['2-Bedroom Flat' => 90_000]]), $units));
        $this->assertSame(['unit_a' => 60_000, 'unit_studio' => 0], $service->annuals($this->charge(['basis' => 'unit-figure', 'amount' => null]), $units));
        $this->assertSame(['unit_a' => 120_000, 'unit_studio' => 120_000], $service->annuals($this->charge(), $units));
    }

    public function test_a_unit_whose_type_has_no_rate_is_not_billed_nothing_and_is_not_reported_as_a_problem(): void
    {
        $this->charge(['basis' => 'by-type', 'amount' => null, 'typeRates' => ['Studio' => 50_000]]);     // unit_a is a 2-bedroom flat

        $out = $this->bill();

        $this->assertSame(0, $out['created']);
        $this->assertSame(0, $out['unbillable']);
        $this->assertSame(0, Invoice::query()->count(), 'no invoice for nothing');
    }

    public function test_a_unit_billed_earlier_is_simply_skipped_when_its_payer_is_gone_not_reported_again(): void
    {
        $this->charge();
        $this->bill();
        Lease::query()->whereKey('lease_a')->update(['status' => 'terminated']);          // nobody left to bill

        $again = $this->bill();

        $this->assertSame(0, $again['unbillable'], 'it was billed already, so there is nothing to chase');
        $this->assertSame(1, $again['skipped']);
        $this->assertSame([], $again['log']);
    }

    public function test_a_budget_is_shared_by_floor_area_and_adds_up_to_the_naira(): void
    {
        $this->unit('unit_a2');
        $this->unit('unit_a3');
        Unit::query()->whereKey('unit_a')->update(['sizeSqm' => 100]);
        $budget = $this->charge(['basis' => 'budget', 'amount' => 1_000_000]);
        $service = app(LevyBillingService::class);
        $units = fn () => Unit::query()->where('propertyId', 'prop_a')->orderBy('id')->get();

        $shares = $service->annuals($budget, $units());
        $this->assertSame(1_000_000, array_sum($shares));
        $this->assertSame([333_333, 333_333, 333_334], collect($shares)->sort()->values()->all());
        $this->assertSame(333_334, $shares['unit_a'], 'the odd naira goes to the first of equal remainders, so a re-run gives the same split');

        Unit::query()->whereKey('unit_a3')->update(['levyExempt' => true]);
        $this->assertSame(['unit_a' => 500_000, 'unit_a2' => 500_000], $service->annuals($budget, $units()));

        Unit::query()->whereKey('unit_a2')->update(['sizeSqm' => null]);
        $this->assertSame(['unit_a' => 1_000_000], $service->annuals($budget, $units()), 'a unit with no floor area has no share to take');
    }

    public function test_a_charge_that_ends_part_way_through_a_period_bills_only_the_days_it_runs(): void
    {
        $this->charge(['cycle' => 'monthly', 'startDate' => '2026-11-01', 'endDate' => '2026-11-25', 'amount' => 1_200_000]);

        $this->bill();

        $this->assertSame([83_333], $this->levies()->pluck('total')->all());        // 25 of 30 days of 100,000
    }

    public function test_a_charge_that_has_ended_bills_nothing(): void
    {
        $this->charge(['startDate' => '2026-01-01', 'endDate' => '2026-06-30']);

        $this->assertSame(0, $this->bill()['created']);
    }

    public function test_a_charge_that_takes_over_the_service_charge_keeps_it_off_the_rent_invoice_and_otherwise_it_stays(): void
    {
        Unit::query()->whereKey('unit_a')->update(['serviceCharge' => 120_000]);
        $types = function () {
            Invoice::query()->delete();
            app(InvoiceGenerationService::class)->run();

            return collect(Invoice::query()->where('leaseId', 'lease_a')->sole()->lineItems)->pluck('type')->all();
        };

        $this->assertSame(['rent', 'service-charge'], $types(), 'with no levy charge the unit figure still rides on the rent invoice');

        $takeover = $this->charge(['basis' => 'unit-figure', 'amount' => null, 'replacesServiceCharge' => true]);
        $this->assertSame(['rent'], $types(), 'the levy charge bills it now, so rent no longer does');

        $takeover->update(['active' => false]);
        $this->assertSame(['rent', 'service-charge'], $types(), 'a switched-off charge hands it back');

        $takeover->update(['active' => true]);
        app(Modules::class)->set('levies', false);
        $this->assertSame(['rent', 'service-charge'], $types(), 'so does the module being off');

        app(Modules::class)->set('levies', true);
        $takeover->update(['replacesServiceCharge' => false]);
        $this->assertSame(['rent', 'service-charge'], $types(), 'and a charge that does not claim it leaves it alone');
    }

    public function test_the_payer_sees_the_levy_invoice_and_late_fees_apply_to_it_like_any_other(): void
    {
        $this->charge();
        $this->bill();
        $invoice = $this->levies()->sole();

        $listed = $this->as($this->w->tenantUser)->getJson('/api/v1/invoices')->assertOk()->json('data.*.id');
        $this->assertContains($invoice->id, $listed);

        app(SettingsService::class)->put('organization', ['lateFeePercent' => 10, 'gracePeriodDays' => 5]);
        Carbon::setTestNow('2026-12-10 09:00:00');
        app(LateFeeService::class)->run();

        $this->assertSame(12_000, $invoice->fresh()->penalty);
    }

    public function test_the_command_bills_each_organization_in_its_own_books(): void
    {
        $this->charge();
        $other = World::organization('org_b', 'Other Estates');
        app(Tenancy::class)->run($other, function () {
            Property::query()->create(['id' => 'prop_o', 'code' => 'PO', 'name' => 'Other Court', 'type' => 'residential', 'status' => 'active', 'owners' => [], 'assignedStaffIds' => []]);
            Building::query()->create(['id' => 'bld_o', 'propertyId' => 'prop_o', 'name' => 'Block', 'code' => 'BO', 'floors' => 1]);
            Unit::query()->create(['id' => 'unit_o', 'buildingId' => 'bld_o', 'propertyId' => 'prop_o', 'code' => 'UO', 'type' => 'Flat', 'status' => 'occupied']);
            Tenant::query()->create(['id' => 'ten_o', 'name' => 'Ola', 'email' => 'ola@o.test', 'phone' => '1']);
            Lease::query()->create(['id' => 'lease_o', 'code' => 'LO', 'unitId' => 'unit_o', 'propertyId' => 'prop_o', 'tenantId' => 'ten_o', 'startDate' => '2026-01-01', 'endDate' => '2027-01-01', 'rent' => 1, 'billingCycle' => 'annual', 'status' => 'active']);
            LevyCharge::query()->create(['id' => 'chg_o', 'propertyId' => 'prop_o', 'name' => 'Levy', 'basis' => 'flat', 'amount' => 24_000, 'cycle' => 'annual', 'startDate' => '2026-01-01', 'active' => true]);
        });

        $this->artisan('pms:generate-levies')->assertSuccessful();

        $mine = app(Tenancy::class)->withoutScope(fn () => Invoice::query()->where('kind', 'levy')->get());
        $this->assertEqualsCanonicalizing(['org_test', 'org_b'], $mine->map(fn ($i) => $i->getRawOriginal('organizationId'))->all());
        $this->assertSame(1, $this->levies()->count(), 'this organization sees only its own levy invoice');
        $this->assertSame('ten_ada', $this->levies()->sole()->tenantId);
        $this->assertSame(24_000, $mine->firstWhere('tenantId', 'ten_o')->total);
    }
}

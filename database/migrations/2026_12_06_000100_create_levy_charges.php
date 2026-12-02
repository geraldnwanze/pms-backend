<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Levies: recurring charges an estate or building raises on its units (service charge, security, sinking fund...), separate
 * from rent. A charge belongs to a property and says how each unit's share is worked out; the daily run turns it into one
 * invoice per unit per billing period, addressed to whoever pays for that unit. Levy invoices carry no lease (an owner who
 * lives in the unit has none), so an invoice now records what kind it is and which charge raised it, and the database
 * itself refuses a second invoice for the same charge, unit and period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('levy_charges', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organizationId')->nullable()->index();
            $t->string('propertyId')->nullable()->index();
            $t->string('name')->nullable();
            $t->string('basis')->nullable();                                   // flat | per-sqm | by-type | unit-figure | budget
            $t->bigInteger('amount')->nullable();                  // ANNUAL naira: per unit (flat), per sqm (per-sqm) or the whole estate (budget)
            $t->jsonb('typeRates')->nullable();                    // by-type: annual naira per unit type
            $t->string('cycle')->nullable();                                   // monthly | quarterly | half-yearly | annual
            $t->string('startDate')->nullable();
            $t->string('endDate')->nullable();
            $t->boolean('active')->default(true);
            $t->boolean('replacesServiceCharge')->default(false);  // true: units' own service-charge figure stops riding on rent invoices
            $t->string('createdAt')->nullable();
        });

        Schema::table('units', function (Blueprint $t) {
            $t->string('levyPayerId')->nullable();                 // the person levied for this unit; empty = the tenant of its current lease
            $t->boolean('levyExempt')->nullable();                 // never levied (a developer's unsold unit, a caretaker's flat)
        });

        Schema::table('invoices', function (Blueprint $t) {
            $t->string('kind')->nullable();                        // null/'rent' = a lease invoice, 'levy' = raised by a levy charge
            $t->string('chargeId')->nullable();
        });

        $g = DB::connection()->getQueryGrammar();
        DB::statement(sprintf(
            'create unique index invoices_charge_unit_period_unique on %s (%s, %s, %s) where %s is not null',
            $g->wrapTable('invoices'), $g->wrap('chargeId'), $g->wrap('unitId'), $g->wrap('periodStart'), $g->wrap('chargeId'),
        ));
    }

    public function down(): void
    {
        DB::statement('drop index if exists invoices_charge_unit_period_unique');

        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['kind', 'chargeId']));
        Schema::table('units', fn (Blueprint $t) => $t->dropColumn(['levyPayerId', 'levyExempt']));
        Schema::dropIfExists('levy_charges');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Levies: recurring charges an estate or building raises on its units (service charge, security, sinking fund...), separate
 * from rent. A charge belongs to a property and says how each unit's share is worked out; the daily run turns it into one
 * invoice per unit per billing period, addressed to whoever pays for that unit. Levy invoices carry no lease (an owner who
 * lives in the unit has none), so an invoice records what kind it is and which charge raised it (`kind`, `chargeId`, and a unit's
 * `levyPayerId` / `levyExempt`, are columns of the invoices and units tables), and the database itself refuses a second invoice for the
 * same charge, unit and period (see the billing-period migration).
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
    }

    public function down(): void
    {
        Schema::dropIfExists('levy_charges');
    }
};

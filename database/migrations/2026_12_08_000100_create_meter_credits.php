<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepaid meters. A prepaid meter holds a credit balance in naira: top-ups add to it and each reading takes what was used away at the
 * meter's rate, so a tenant can see what is left. Every movement is a row in `meter_credits`, and the balance on the meter is only ever
 * changed together with a row, under the meter's row lock; the database refuses a second credit for the same payment. (The meter's own
 * columns, `prepaid`, `creditBalance` and the low-credit alert markers, are part of the meters table.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meter_credits', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organizationId')->nullable()->index();
            $t->string('meterId')->nullable()->index();
            $t->string('unitId')->nullable();
            $t->string('propertyId')->nullable()->index();
            $t->string('tenantId')->nullable();                // who held the unit at the time
            $t->string('kind')->nullable();                    // opening | topup | usage | adjustment | refund
            $t->bigInteger('amount')->nullable();              // signed naira: credit in is positive, use and refunds negative
            $t->bigInteger('balanceAfter')->nullable();
            $t->float('units')->nullable();                    // usage: units consumed
            $t->float('rate')->nullable();                     // usage: naira per unit applied
            $t->float('fromReading')->nullable();
            $t->float('reading')->nullable();
            $t->string('date')->nullable();
            $t->string('method')->nullable();                  // topup: cash | transfer | online | other
            $t->string('reference')->nullable();
            $t->string('paymentId')->nullable();               // topup paid online: the payment that bought it
            $t->text('note')->nullable();
            $t->string('createdById')->nullable();
            $t->string('createdAt')->nullable();
        });

        $g = DB::connection()->getQueryGrammar();
        DB::statement(sprintf(
            'create unique index meter_credits_payment_unique on %s (%s) where %s is not null',
            $g->wrapTable('meter_credits'), $g->wrap('paymentId'), $g->wrap('paymentId'),
        ));
    }

    public function down(): void
    {
        DB::statement('drop index if exists meter_credits_payment_unique');
        Schema::dropIfExists('meter_credits');
    }
};

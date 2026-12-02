<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demand notices: the formal "this is overdue" a manager sends a unit's payer for its unpaid levies. One row per notice sent,
 * so there is a record of what was demanded, of whom and when (and so a unit is not pestered every day).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demand_notices', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organizationId')->nullable()->index();
            $t->string('code')->nullable();
            $t->string('propertyId')->nullable()->index();
            $t->string('unitId')->nullable()->index();
            $t->string('payerId')->nullable();             // the person demanded of (a tenant record)
            $t->string('issuedOn')->nullable();
            $t->string('issuedById')->nullable();
            $t->bigInteger('amount')->nullable();          // what was overdue when it was sent
            $t->string('oldestDueDate')->nullable();
            $t->jsonb('invoiceIds')->nullable();
            $t->text('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demand_notices');
    }
};

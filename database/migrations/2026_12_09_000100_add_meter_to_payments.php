<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An online top-up of a prepaid meter is a payment that is not for an invoice: it records which meter it is for, and when Paystack
 * confirms it the meter is credited (see MeterCreditService::creditFromPayment). The ledger already refuses a second credit for one payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->string('meterId')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('meterId'));
    }
};

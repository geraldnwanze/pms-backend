<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paid subscriptions (monthly, by card).
 *
 * `subscriptions` holds a customer's subscription and the saved card token (encrypted, never serialised); `billing_charges` is its
 * history: every checkout, renewal, upgrade and card check, with the Paystack reference. Both belong to an organization like
 * everything else. The organization itself gets `paidUntil` (the end of the period that is paid for, which drives its plan state)
 * and `suspendedReason` (why an account was suspended, so a non-paying account can still sign in to pay).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organizationId')->nullable()->index();
            $t->string('plan');
            $t->string('status')->default('pending');         // pending | active | past_due | cancelled
            $t->string('email');                              // Paystack wants the customer's email on every charge
            $t->text('authorizationCode')->nullable();        // encrypted via the model cast; null when the card cannot be charged again
            $t->string('cardBrand')->nullable();
            $t->string('last4', 4)->nullable();
            $t->string('expMonth', 2)->nullable();
            $t->string('expYear', 4)->nullable();
            $t->string('bank')->nullable();
            $t->string('signature')->nullable();
            $t->string('currentPeriodStart')->nullable();
            $t->string('currentPeriodEnd')->nullable();
            $t->boolean('cancelAtPeriodEnd')->default(false);
            $t->string('pendingPlan')->nullable();            // a downgrade that takes effect at the next renewal
            $t->integer('failedAttempts')->default(0);
            $t->string('nextAttemptAt')->nullable();
            $t->string('startedAt')->nullable();
            $t->string('cancelledAt')->nullable();
            $t->string('createdAt');
        });

        Schema::create('billing_charges', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('organizationId')->nullable()->index();
            $t->string('subscriptionId')->index();
            $t->string('reference')->unique();
            $t->string('kind');                               // subscribe | renewal | upgrade | card
            $t->string('plan');
            $t->integer('amount');                            // naira
            $t->string('status')->default('initiated');       // initiated | pending | success | failed
            $t->integer('attempt')->default(1);
            $t->string('periodStart')->nullable();
            $t->string('periodEnd')->nullable();
            $t->string('message')->nullable();
            $t->string('createdAt');
            $t->string('paidAt')->nullable();
        });

        Schema::table('organizations', function (Blueprint $t) {
            $t->string('paidUntil')->nullable();
            $t->string('suspendedReason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn(['paidUntil', 'suspendedReason']);
        });
        Schema::dropIfExists('billing_charges');
        Schema::dropIfExists('subscriptions');
    }
};

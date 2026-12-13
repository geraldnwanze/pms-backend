<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-customer (SaaS). An organization is one customer account. Every record belongs to exactly one, through `organizationId` (a column
 * of each table's own create migration), and the models enforce it (see App\Models\Concerns\BelongsToOrganization). A user belongs to one
 * organization too; a platform operator has none. The row also holds what used to live in the global `settings` table (its profile and
 * integration switches, and its switched-off modules), its plan and trial, its subscription state, its own Paystack account for rent, and
 * whether the platform has suspended it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('status')->default('active');       // active | suspended
            $t->jsonb('settings')->nullable();              // organization profile + integration switches
            $t->jsonb('modules')->nullable();               // {"disabled": [...]}
            $t->string('createdAt')->nullable();

            // The plan, and where the customer stands with paying for it.
            $t->string('plan')->nullable();
            $t->string('trialEndsAt')->nullable();
            $t->string('subscribedAt')->nullable();
            $t->string('paidUntil')->nullable();
            $t->string('suspendedReason')->nullable();      // non-payment | operator

            // The platform suspending a customer (see the platform console).
            $t->string('suspendedAt')->nullable();
            $t->text('suspensionNote')->nullable();

            // The customer's own Paystack account: rent is collected into it, never into the platform's.
            $t->string('paystackPublicKey')->nullable();
            $t->text('paystackSecretKey')->nullable();      // encrypted via the model cast
            $t->string('paystackWebhookToken')->nullable()->unique();
            $t->string('paystackConnectedAt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};

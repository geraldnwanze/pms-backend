<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plans and trials. `plan` is the plan whose unit cap and modules apply (during a trial, the trial's plan);
 * `trialEndsAt` set means "on a trial until then"; `subscribedAt` set means the organization is paying (or has been
 * activated by hand) and is no longer on a trial.
 *
 * Organizations that already exist are customers from before plans: they keep everything (Enterprise, no cap) and
 * are marked subscribed, so nothing they use stops working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('plan')->nullable();
            $t->string('trialEndsAt')->nullable();
            $t->string('subscribedAt')->nullable();
        });

        DB::table('organizations')->update(['plan' => 'enterprise', 'subscribedAt' => now()->toIso8601String()]);
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn(['plan', 'trialEndsAt', 'subscribedAt']);
        });
    }
};

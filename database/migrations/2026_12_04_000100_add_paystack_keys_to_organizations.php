<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Each customer collects rent into its own Paystack account.
 *
 * `paystackSecretKey` is encrypted at rest and never serialised. `paystackWebhookToken` is not a secret (every webhook is still verified
 * with the customer's secret key): it only says *which* customer a webhook is for, so the right key can be used to check it.
 *
 * Until now every customer's rent went through the one Paystack account the server was configured with. Organizations that already exist
 * were that account's users, so they are given those same keys: nothing about how they get paid changes until they connect their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->string('paystackPublicKey')->nullable();
            $t->text('paystackSecretKey')->nullable();
            $t->string('paystackWebhookToken')->nullable()->unique();
            $t->string('paystackConnectedAt')->nullable();
        });

        $secret = config('services.paystack.secret_key');
        if (blank($secret)) {
            return;
        }

        foreach (DB::table('organizations')->pluck('id') as $id) {
            DB::table('organizations')->where('id', $id)->update([
                'paystackPublicKey' => config('services.paystack.public_key'),
                'paystackSecretKey' => Crypt::encryptString($secret),
                'paystackWebhookToken' => Str::random(40),
                'paystackConnectedAt' => now()->toIso8601String(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropUnique(['paystackWebhookToken']);
            $t->dropColumn(['paystackPublicKey', 'paystackSecretKey', 'paystackWebhookToken', 'paystackConnectedAt']);
        });
    }
};

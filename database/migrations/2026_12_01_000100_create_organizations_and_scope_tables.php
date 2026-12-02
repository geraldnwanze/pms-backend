<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Multi-customer (SaaS) foundation.
 *
 * An organization is one customer account. Every record belongs to exactly one, through `organizationId`, and the
 * models enforce it (see App\Models\Concerns\BelongsToOrganization). A user belongs to one organization too; a
 * platform operator has none. The organization row also holds what used to live in the global `settings` table:
 * its profile and integration switches (`settings`) and its switched-off modules (`modules`).
 *
 * Installs that already hold data are moved into a single "default" organization so nothing is lost.
 */
return new class extends Migration
{
    /** Every table whose rows belong to an organization. */
    private const TABLES = [
        'users', 'properties', 'buildings', 'units', 'tenants', 'leases', 'invoices', 'payments', 'maintenance',
        'expenses', 'vendors', 'inspections', 'meters', 'listings', 'leads', 'documents', 'notifications', 'notices',
        'messages', 'audit', 'tasks', 'events', 'property_members', 'auto_debit_mandates', 'auto_debit_setups',
        'auto_debit_attempts', 'maintenance_payouts', 'push_subscriptions', 'utility_bill_runs',
    ];

    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('status')->default('active');      // active | suspended
            $t->jsonb('settings')->nullable();            // organization profile + integration switches
            $t->jsonb('modules')->nullable();             // {"disabled": [...]}
            $t->string('createdAt')->nullable();
        });

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('organizationId')->nullable()->index();
            });
        }

        $this->moveExistingDataIntoDefaultOrganization();
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex($table.'_organizationid_index');
                $t->dropColumn('organizationId');
            });
        }

        Schema::dropIfExists('organizations');
    }

    private function moveExistingDataIntoDefaultOrganization(): void
    {
        if (! DB::table('users')->exists() && ! DB::table('properties')->exists()) {
            return;
        }

        $stored = DB::table('settings')->pluck('value', 'key')->map(fn ($v) => json_decode((string) $v, true) ?: []);
        $name = $stored['organization']['name'] ?? 'EstateHub';

        DB::table('organizations')->insert([
            'id' => 'org_default',
            'name' => $name,
            'slug' => Str::slug($name) ?: 'default',
            'status' => 'active',
            'settings' => json_encode(array_filter([
                'organization' => $stored['organization'] ?? null,
                'integrations' => $stored['integrations'] ?? null,
            ])),
            'modules' => json_encode($stored['modules'] ?? ['disabled' => []]),
            'createdAt' => now()->toIso8601String(),
        ]);

        foreach (self::TABLES as $table) {
            DB::table($table)->whereNull('organizationId')->update(['organizationId' => 'org_default']);
        }
    }
};

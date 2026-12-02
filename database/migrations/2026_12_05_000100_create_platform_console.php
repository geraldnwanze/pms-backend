<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The platform operator console.
 *
 * `platform_actions` is the operators' own log: who did what to which customer, and when. It belongs to no customer (it is the platform's, so
 * it has no organization), and no customer can reach it. The organization row also remembers when it was suspended and the operator's private
 * note about why, which the customer never sees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_actions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('operatorId')->nullable();           // null: done from the command line
            $t->string('operatorName');
            $t->string('organizationId')->nullable()->index();
            $t->string('organizationName')->nullable();     // as it was then, so the log still reads if the customer is renamed or removed
            $t->string('action');                           // suspend | restore | extend-trial | extend-paid | set-plan
            $t->text('summary');
            $t->string('createdAt')->index();
        });

        Schema::table('organizations', function (Blueprint $t) {
            $t->string('suspendedAt')->nullable();
            $t->text('suspensionNote')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropColumn(['suspendedAt', 'suspensionNote']);
        });
        Schema::dropIfExists('platform_actions');
    }
};

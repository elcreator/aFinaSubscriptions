<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R03: the plan a member's level comes from, the upgrade waiting for its payment, credit revocations. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('afsub_members', 'plan_code')) {
            Schema::table('afsub_members', function (Blueprint $table) {
                $table->string('plan_code', 64)->nullable();
                $table->uuid('subscription_uuid')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_members', 'plan_code')) {
            Schema::table('afsub_members', function (Blueprint $table) {
                $table->dropColumn(['plan_code', 'subscription_uuid']);
            });
        }
    }
};

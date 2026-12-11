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

        if (!Schema::hasColumn('afsub_subscriptions', 'pending_update_ref')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->string('pending_update_ref', 128)->nullable();
                $table->string('pending_update_plan_code', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_subscriptions', 'pending_update_ref')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropColumn(['pending_update_ref', 'pending_update_plan_code']);
            });
        }

        if (Schema::hasColumn('afsub_members', 'plan_code')) {
            Schema::table('afsub_members', function (Blueprint $table) {
                $table->dropColumn(['plan_code', 'subscription_uuid']);
            });
        }
    }
};

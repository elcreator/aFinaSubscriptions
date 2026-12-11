<?php

use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Plans\InvalidPlanConfig;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // Members from before: their first same-level plan change must still be told. Needs a valid plan config; without
        // one the rows learn their plan at their next sync instead.
        if (Container::getInstance()->bound(PlanCatalog::class)
            && DB::table('afsub_members')->whereNotNull('level')->whereNull('plan_code')->exists()) {
            try {
                Container::getInstance()->make(Members::class)->backfillPlans();
            } catch (InvalidPlanConfig) {
            }
        }

        if (!Schema::hasColumn('afsub_subscriptions', 'pending_update_ref')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->string('pending_update_ref', 128)->nullable();
                $table->string('pending_update_plan_code', 64)->nullable();
            });
        }

        if (!Schema::hasColumn('afsub_refunds', 'revoke')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                // The manager's credits decision (JSON kind => units), applied once the refund is confirmed; null: decide later.
                $table->string('revoke', 1024)->nullable();
            });
        }

        if (!Schema::hasColumn('afsub_mails', 'data')) {
            Schema::table('afsub_mails', function (Blueprint $table) {
                // What a refund mail tells (amounts, codes, the manager's reason), JSON; no address.
                $table->string('data', 1024)->nullable();
            });
        }

        if (!Schema::hasTable('afsub_revocations')) {
            Schema::create('afsub_revocations', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('subscription_id');
                $table->unsignedBigInteger('period_id');
                $table->string('allowance_id', 128);
                $table->string('kind', 64);
                $table->string('refund_id', 36);
                $table->string('source', 16);
                $table->unsignedBigInteger('refunded_minor');
                $table->unsignedInteger('proposed');
                $table->unsignedInteger('revoke')->nullable();
                $table->string('status', 16);
                $table->string('actor_id', 64)->nullable();
                $table->string('reason', 255)->nullable();
                $table->unsignedInteger('revision')->nullable();
                $table->string('event_id', 36)->nullable();
                $table->string('observed_at', 24);
                $table->string('decided_at', 24)->nullable();
                $table->timestamps();
                $table->unique(['refund_id', 'allowance_id']);
                $table->index(['subscription_id', 'id']);
                $table->index(['allowance_id', 'status']);
                $table->index('status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afsub_revocations');

        if (Schema::hasColumn('afsub_mails', 'data')) {
            Schema::table('afsub_mails', function (Blueprint $table) {
                $table->dropColumn('data');
            });
        }

        if (Schema::hasColumn('afsub_refunds', 'revoke')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                $table->dropColumn('revoke');
            });
        }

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

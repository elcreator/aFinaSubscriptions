<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R02: what a refund row needs to follow up its outcome: the amount due before earlier refunds (for a retry), when it
 * ended access, and when the provider cancel was last asked (to reconcile it with later subscription states).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('afsub_refunds', 'due_minor')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                $table->unsignedBigInteger('due_minor')->nullable();
                $table->string('ended_access_at', 24)->nullable();
                $table->string('cancel_requested_at', 24)->nullable();
            });

            // A refund that reached its provider cancel had ended access first.
            // Query builder, not raw SQL: the site's table prefix must reach the subquery too.
            DB::table('afsub_refunds')->whereNotNull('provider_cancel')->update([
                'ended_access_at' => DB::table('afsub_subscriptions')->select('revoked_at')
                    ->whereColumn('afsub_subscriptions.id', 'afsub_refunds.subscription_id'),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_refunds', 'due_minor')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                $table->dropColumn(['due_minor', 'ended_access_at', 'cancel_requested_at']);
            });
        }
    }
};

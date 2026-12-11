<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R04: data-subject erasure of a subscription, the erasure request waiting on one that still bills, and the provider checkout call in flight. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('afsub_subscriptions', 'erased_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->string('erased_at', 24)->nullable();
                $table->string('erasure_id', 64)->nullable();
                $table->string('erasure_requested_at', 24)->nullable();
                $table->index('erasure_requested_at');
            });
        }

        if (!Schema::hasColumn('afsub_subscriptions', 'checkout_call_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->string('checkout_call_at', 24)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_subscriptions', 'checkout_call_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropColumn('checkout_call_at');
            });
        }

        if (Schema::hasColumn('afsub_subscriptions', 'erased_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropIndex(['erasure_requested_at']);
                $table->dropColumn(['erased_at', 'erasure_id', 'erasure_requested_at']);
            });
        }
    }
};

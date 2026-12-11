<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R04: data-subject erasure of a subscription, the erasure request waiting on one that still bills, and the provider checkout calls not settled yet. */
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

        if (!Schema::hasColumn('afsub_subscriptions', 'checkout_ref')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->string('checkout_ref', 191)->nullable();
            });
        }

        if (!Schema::hasTable('afsub_checkout_calls')) {
            Schema::create('afsub_checkout_calls', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('subscription_id')->index();
                $table->string('called_at', 24);
                $table->string('answered_at', 24)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('afsub_checkout_calls');

        if (Schema::hasColumn('afsub_subscriptions', 'checkout_ref')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropColumn('checkout_ref');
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

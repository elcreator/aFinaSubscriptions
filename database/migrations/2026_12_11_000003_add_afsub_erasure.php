<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R04: data-subject erasure of a subscription, and the erasure request waiting on one that still bills. */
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
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_subscriptions', 'erased_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropIndex(['erasure_requested_at']);
                $table->dropColumn(['erased_at', 'erasure_id', 'erasure_requested_at']);
            });
        }
    }
};

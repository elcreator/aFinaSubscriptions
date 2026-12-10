<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

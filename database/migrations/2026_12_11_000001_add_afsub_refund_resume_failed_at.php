<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R02c: when the tick last failed to resume a refund's provider cancel, so a bounded pass moves on past failing rows. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('afsub_refunds', 'cancel_resume_failed_at')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                $table->string('cancel_resume_failed_at', 24)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('afsub_refunds', 'cancel_resume_failed_at')) {
            Schema::table('afsub_refunds', function (Blueprint $table) {
                $table->dropColumn('cancel_resume_failed_at');
            });
        }
    }
};

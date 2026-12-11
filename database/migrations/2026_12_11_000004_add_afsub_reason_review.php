<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** R05: the time an erasure marked a staff free-text reason for review, until an operator clears it. */
return new class extends Migration
{
    private const TABLES = ['afsub_refunds', 'afsub_revocations'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasColumn($name, 'reason_review_at')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('reason_review_at', 24)->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'reason_review_at')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropIndex(['reason_review_at']);
                    $table->dropColumn('reason_review_at');
                });
            }
        }
    }
};

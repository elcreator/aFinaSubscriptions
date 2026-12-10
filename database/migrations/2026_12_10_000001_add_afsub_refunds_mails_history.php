<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R02: access revoked by a refund or a withdrawal, the package's refund intents, the mail outbox and the member
 * history. Times are RFC 3339 UTC strings with milliseconds, as in the first migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('afsub_subscriptions', 'revoked_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                // Set once by a refund or a withdrawal: access ended here at once, whatever the provider reports later.
                $table->string('revoked_at', 24)->nullable();
                $table->string('revoke_reason', 16)->nullable();
            });
        }

        // One package refund per period: written before the kernel is asked, so a crash never sends a second amount.
        if (!Schema::hasTable('afsub_refunds')) {
            Schema::create('afsub_refunds', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('subscription_id');
                $table->unsignedBigInteger('period_id')->unique();
                // end_now (refund the last period and end) or withdrawal (pro rata in the withdrawal window).
                $table->string('kind', 16);
                $table->string('payment_id', 191);
                $table->unsignedBigInteger('amount_minor');
                $table->char('currency', 3);
                $table->unsignedSmallInteger('attempt')->default(1);
                $table->string('idempotency_key', 191);
                $table->string('reason', 255);
                $table->string('actor_id', 64);
                $table->string('withdrawn_at', 24)->nullable();
                // intent, refused, covered, or the kernel's refund status (requested, pending, unknown, confirmed, failed).
                $table->string('status', 16);
                $table->string('refund_id', 36)->nullable();
                $table->string('error_code', 64)->nullable();
                // The provider cancel that follows: its last answer and attempt (a rejected or failed one is asked again with a new key).
                $table->string('provider_cancel', 16)->nullable();
                $table->unsignedSmallInteger('cancel_attempt')->default(0);
                $table->timestamps();
                $table->index('subscription_id');
            });
        }

        // Mails to members, once per subscription, kind and occasion (ref).
        if (!Schema::hasTable('afsub_mails')) {
            Schema::create('afsub_mails', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('subscription_id');
                $table->string('kind', 16);
                $table->string('ref', 64);
                $table->string('status', 16);
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->string('lease_until', 24)->nullable();
                $table->string('sent_at', 24)->nullable();
                $table->string('error', 191)->nullable();
                $table->timestamps();
                $table->unique(['subscription_id', 'kind', 'ref']);
                $table->index(['status', 'lease_until']);
            });
        }

        // Append-only member history: status and plan changes, failed attempts and refunds. No personal data.
        if (!Schema::hasTable('afsub_history')) {
            Schema::create('afsub_history', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('subscription_id');
                $table->string('at', 24);
                $table->string('kind', 16);
                $table->string('from', 64)->nullable();
                $table->string('to', 64)->nullable();
                $table->string('actor_id', 64)->nullable();
                $table->timestamps();
                $table->index(['subscription_id', 'at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['afsub_history', 'afsub_mails', 'afsub_refunds'] as $table) {
            Schema::dropIfExists($table);
        }

        if (Schema::hasColumn('afsub_subscriptions', 'revoked_at')) {
            Schema::table('afsub_subscriptions', function (Blueprint $table) {
                $table->dropColumn(['revoked_at', 'revoke_reason']);
            });
        }
    }
};

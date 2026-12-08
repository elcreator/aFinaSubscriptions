<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * aFinaSubscriptions tables. Times are RFC 3339 UTC strings with milliseconds (`2026-12-08T10:00:00.000Z`), so
 * they compare as text and never shift with a server time zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('afsub_subscriptions')) {
            Schema::create('afsub_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('environment', 8);
                $table->string('local_user_id', 20);
                $table->string('connection_id', 36);
                $table->string('subscription_ref', 128)->nullable();
                $table->string('intent_key', 64)->nullable();
                $table->string('plan_code', 64)->nullable();
                // The plan whose level is given: the paid one (see upgrade.grant_on), never above the provider's.
                $table->string('granted_plan_code', 64)->nullable();
                // The end of the contiguous accepted periods from the provider's current period on (PeriodSettler::coverage).
                $table->string('covered_until', 24)->nullable();
                $table->string('status', 16);
                $table->string('provider_status', 16)->nullable();
                $table->string('price_ref', 191)->nullable();
                $table->string('current_period_start', 24)->nullable();
                $table->string('current_period_end', 24)->nullable();
                $table->boolean('cancel_at_period_end')->default(false);
                $table->string('canceled_at', 24)->nullable();
                $table->string('pending_plan_code', 64)->nullable();
                $table->string('pending_price_ref', 191)->nullable();
                $table->string('pending_effective_at', 24)->nullable();
                $table->string('failing_since', 24)->nullable();
                $table->string('past_due_since', 24)->nullable();
                $table->string('grace_until', 24)->nullable();
                $table->string('ended_at', 24)->nullable();
                $table->string('deadline_at', 24)->nullable();
                $table->string('last_paid_at', 24)->nullable();
                $table->unsignedInteger('paid_periods')->default(0);
                $table->unsignedBigInteger('kernel_revision')->default(0);
                $table->string('observed_at', 24)->nullable();
                $table->unsignedBigInteger('revision')->default(1);
                $table->string('attention', 64)->nullable();
                $table->string('cancel_requested_at', 24)->nullable();
                $table->string('reconciled_at', 24)->nullable();
                // The grace-end cancel: a claim taken under the locks before the provider call, and its outcome
                // (claimed, superseded by a recovery, requested, rejected) with the grace window it was for.
                $table->string('grace_cancel_claim', 36)->nullable();
                $table->string('grace_cancel_claimed_at', 24)->nullable();
                $table->string('grace_cancel_status', 16)->nullable();
                $table->string('grace_cancel_window', 24)->nullable();
                $table->timestamps();
                $table->unique(['connection_id', 'subscription_ref']);
                $table->unique(['environment', 'local_user_id', 'intent_key']);
                $table->index(['environment', 'local_user_id']);
                $table->index('deadline_at');
            });
        }

        if (!Schema::hasTable('afsub_periods')) {
            Schema::create('afsub_periods', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('environment', 8);
                $table->string('connection_id', 36);
                $table->string('invoice_ref', 128);
                $table->string('subscription_ref', 128);
                $table->unsignedBigInteger('subscription_id')->nullable();
                $table->string('billing_reason', 16);
                $table->string('period_start', 24)->nullable();
                $table->string('period_end', 24)->nullable();
                $table->string('plan_code', 64)->nullable();
                $table->string('price_ref', 191)->default('');
                $table->unsignedBigInteger('amount_minor');
                $table->char('currency', 3);
                $table->string('payment_id', 191);
                $table->string('paid_at', 24);
                $table->string('status', 16);
                $table->string('attention', 64)->nullable();
                $table->string('order_source', 64)->nullable();
                $table->string('order_type', 64)->nullable();
                $table->string('order_id', 64)->nullable();
                $table->string('allocation', 16)->nullable();
                $table->string('event_id', 36);
                // refund_due: money taken for a subscription the grace-end cancel ended; R02 refunds it. It pays for no access.
                $table->string('refund_status', 16)->nullable();
                $table->string('refund_reason', 32)->nullable();
                $table->string('refund_alerted_at', 24)->nullable();
                // Paid while a grace-end cancel was claimed: its allowance waits until the claim resolves without a refund.
                $table->boolean('allowance_pending')->default(false);
                $table->timestamps();
                $table->index('refund_status');
                $table->unique(['connection_id', 'invoice_ref']);
                $table->index(['status', 'id']);
                $table->index('subscription_id');
            });
        }

        if (!Schema::hasTable('afsub_members')) {
            Schema::create('afsub_members', function (Blueprint $table) {
                $table->id();
                $table->string('environment', 8);
                $table->string('local_user_id', 20);
                $table->string('level', 64)->nullable();
                $table->boolean('past_due')->default(false);
                $table->unsignedBigInteger('revision')->default(0);
                $table->timestamps();
                $table->unique(['environment', 'local_user_id']);
            });
        }

        if (!Schema::hasTable('afsub_grants')) {
            Schema::create('afsub_grants', function (Blueprint $table) {
                $table->id();
                $table->string('allowance_id', 128)->unique();
                $table->unsignedBigInteger('subscription_id');
                $table->unsignedBigInteger('period_id');
                $table->string('kind', 64);
                $table->unsignedInteger('quantity');
                $table->string('period_end', 24);
                $table->string('event_id', 36);
                $table->timestamps();
                $table->unique(['subscription_id', 'kind', 'period_end']);
            });
        }

        // Failed invoices of a subscription not linked yet, applied once it is: the grace window opens at the first failure.
        if (!Schema::hasTable('afsub_failures')) {
            Schema::create('afsub_failures', function (Blueprint $table) {
                $table->id();
                $table->string('connection_id', 36);
                $table->string('subscription_ref', 128);
                $table->string('invoice_ref', 128);
                $table->string('failed_at', 24);
                $table->string('event_id', 36);
                $table->timestamps();
                $table->unique(['connection_id', 'invoice_ref', 'failed_at']);
                $table->index(['connection_id', 'subscription_ref']);
            });
        }

        // One open checkout per member and environment: a second form never opens a second provider session.
        if (!Schema::hasTable('afsub_checkouts')) {
            Schema::create('afsub_checkouts', function (Blueprint $table) {
                $table->id();
                $table->string('environment', 8);
                $table->string('local_user_id', 20);
                $table->unsignedBigInteger('subscription_id')->nullable();
                $table->string('plan_code', 64)->nullable();
                $table->string('expires_at', 24)->nullable();
                $table->timestamps();
                $table->unique(['environment', 'local_user_id']);
            });
        }

        if (!Schema::hasTable('afsub_consents')) {
            Schema::create('afsub_consents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('subscription_id')->unique();
                $table->string('environment', 8);
                $table->string('local_user_id', 20);
                $table->string('plan_code', 64);
                // service or content: which withdrawal rules the consent was given under.
                $table->string('mode', 8);
                $table->string('text_version', 32);
                $table->unsignedSmallInteger('period_days');
                $table->string('accepted_at', 24);
                $table->string('order_source', 64)->nullable();
                $table->string('order_id', 64)->nullable();
                // The confirmation outbox (ConsentRecorded): due with the first accepted period, announced once every
                // listener took it. The lease is a claim or the back-off after a failure: no attempt before it.
                $table->string('announce_due_at', 24)->nullable();
                $table->string('announced_at', 24)->nullable();
                $table->unsignedSmallInteger('announce_attempts')->default(0);
                $table->string('announce_lease_until', 24)->nullable();
                $table->string('announce_error', 191)->nullable();
                $table->timestamps();
                $table->index(['announced_at', 'announce_due_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['afsub_consents', 'afsub_checkouts', 'afsub_failures', 'afsub_grants', 'afsub_members', 'afsub_periods', 'afsub_subscriptions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

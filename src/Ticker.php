<?php

namespace Elcreator\aFinaSubscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The scheduled pass (`afsub:tick`, every minute). It never charges: it lets deadlines pass (grace window, end of a
 * canceled period), asks the provider once to end a subscription whose grace ran out (claimed first, then re-read at the provider), reads back a scheduled price
 * change still shown after its time, settles periods that waited for their subscription, re-applies allocations
 * the kernel still holds, hands due consent confirmations to listeners (counting those still undelivered) and purges
 * consent evidence past its retention. Each step is bounded and safe to repeat.
 */
final class Ticker
{
    public const ACTOR = 'afinasubscriptions:tick';

    /**
     * @param \Closure(): RecurringPayments $recurring
     * @param \Closure(): ConnectionRepository $connections
     * @param \Closure(): SubscriptionInvoices $invoices
     */
    public function __construct(
        private StateApplier $applier,
        private SubscriptionStore $store,
        private Settings $settings,
        private Clock $clock,
        private \Closure $recurring,
        private \Closure $connections,
        private \Closure $invoices,
        private Consents $consents,
        private PeriodSettler $periods,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, int> counts per step */
    public function run(int $limit = 100): array
    {
        $now = $this->clock->now();

        return [
            'expired' => $this->expire($now, $limit),
            'cancel_requested' => $this->cancelAfterGrace($limit),
            'reconciled' => $this->reconcile($now, $limit),
            'settled' => $this->settleWaiting($limit),
            'reallocated' => $this->reallocate($limit),
            'announced' => $this->consents->announce(null, $limit),
            'unannounced' => $this->unannounced(),
            'refund_due' => $this->refundsDue($limit),
            // Consent evidence is kept for the limitation period after the subscription ended (LB-SK-CIVIL-101, LB-EU-GDPR-5-1-CE).
            'purged' => $this->consents->purge(Time::addYears($now, -$this->settings->retentionYears), $limit),
        ];
    }

    private function expire(string $now, int $limit): int
    {
        $count = 0;

        foreach (DB::table(SubscriptionStore::TABLE)->whereNotNull('deadline_at')->where('deadline_at', '<=', $now)->orderBy('deadline_at')
            ->limit($limit)->pluck('id') as $id) {
            $count += $this->applier->expire((int) $id) === null ? 0 : 1;
        }

        return $count;
    }

    /**
     * A grace window that ran out while the provider still retries: ask it once to end the subscription now.
     *
     * No lock is held over a provider call, so each row is first claimed under its lock; a recovery applied while
     * the claim stands marks it superseded. Right before the cancel the provider's own state is read again: one that
     * is no longer past due is not canceled. What remains is the provider round trip itself: a cancel the provider
     * took after a recovery leaves the recovery's money refund_due and raises RECOVERED_AFTER_GRACE_CANCEL.
     */
    private function cancelAfterGrace(int $limit): int
    {
        $count = 0;
        $ids = DB::table(SubscriptionStore::TABLE)->where('status', Status::ENDED)->where('provider_status', SubscriptionContract::PAST_DUE)
            ->whereNull('cancel_requested_at')->whereNotNull('subscription_ref')->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            $claimed = $this->applier->claimGraceCancel((int) $id);

            if ($claimed === null) {
                continue;
            }

            try {
                $recurring = ($this->recurring)();
                $context = $this->context($claimed);

                if ($recurring->subscription($context, (string) $claimed->subscription_ref)->status !== SubscriptionContract::PAST_DUE) {
                    $this->applier->releaseGraceCancel($claimed);

                    continue;
                }

                $answer = $recurring->cancel($context, (string) $claimed->subscription_ref, false, 'afsub:grace-end:' . $claimed->uuid . ':' . $claimed->grace_until);
            } catch (\Throwable $e) {
                $this->warn('grace cancel', $e);
                $this->applier->releaseGraceCancel($claimed);

                continue;
            }

            if ($answer->status === OutcomeStatus::UNKNOWN) {
                $this->applier->releaseGraceCancel($claimed); // the same key asks again on the next pass, never sending twice

                continue;
            }

            $count += $this->applier->graceCancelAnswered($claimed, $answer->status === OutcomeStatus::REJECTED) === 'requested' ? 1 : 0;
        }

        return $count;
    }

    /** A scheduled change still shown well after its time: read the subscription back, which records its state. */
    private function reconcile(string $now, int $limit): int
    {
        $count = 0;
        $due = Time::addMinutes($now, -$this->settings->pendingAfterMinutes);
        $since = Time::addMinutes($now, -$this->settings->reconcileEveryMinutes);
        $rows = DB::table(SubscriptionStore::TABLE)->whereNotNull('pending_effective_at')->where('pending_effective_at', '<=', $due)
            ->whereNotNull('subscription_ref')->where(static fn ($q) => $q->whereNull('reconciled_at')->orWhere('reconciled_at', '<=', $since))
            ->orderBy('id')->limit($limit)->get();

        foreach ($rows as $row) {
            DB::table(SubscriptionStore::TABLE)->where('id', $row->id)->update(['reconciled_at' => $now, 'updated_at' => Carbon::now()]);

            try {
                ($this->recurring)()->subscription($this->context($row), (string) $row->subscription_ref);
                $count++;
            } catch (\Throwable $e) {
                $this->warn('reconcile', $e);
            }
        }

        return $count;
    }

    private function settleWaiting(int $limit): int
    {
        $count = 0;
        $refs = DB::table(PeriodSettler::TABLE . ' as p')->join(SubscriptionStore::TABLE . ' as s', static function ($join) {
            $join->on('s.connection_id', '=', 'p.connection_id')->on('s.subscription_ref', '=', 'p.subscription_ref');
        })->where('p.status', PeriodSettler::UNLINKED)->distinct()->limit($limit)->get(['p.connection_id', 'p.subscription_ref']);

        foreach ($refs as $ref) {
            $count += $this->applier->settleWaiting((string) $ref->connection_id, (string) $ref->subscription_ref);
        }

        return $count;
    }

    /** An allocation the kernel still holds (e.g. reserved while the payment arrived): allocate() again repairs it. */
    private function reallocate(int $limit): int
    {
        $count = 0;
        $invoices = ($this->invoices)();

        foreach ($invoices->held($limit) as $held) {
            $period = DB::table(PeriodSettler::TABLE)->where('connection_id', $held['connection_id'])->where('invoice_ref', $held['invoice_ref'])
                ->where('status', PeriodSettler::ALLOCATED)->first();

            if ($period === null) {
                continue;
            }

            try {
                $invoices->allocate((string) $period->connection_id, (string) $period->invoice_ref, (string) $period->order_source,
                    (string) $period->order_type, (string) $period->order_id);
                $count++;
            } catch (\Throwable $e) {
                $this->warn('reallocate', $e);
            }
        }

        return $count;
    }

    /** Confirmations still due after this pass; the operator sees them in the log and in afsub_consents.announce_error. */
    private function unannounced(): int
    {
        $count = $this->consents->unannounced();

        if ($count > 0) {
            $this->logger?->warning("aFinaSubscriptions: {$count} consent confirmation(s) not delivered yet; see afsub_consents.announce_error.");
        }

        return $count;
    }

    /** Periods whose money is due back (R02 refunds them): alerts not sent yet go out, and the operator sees the count. */
    private function refundsDue(int $limit): int
    {
        $this->periods->alertRefunds($limit);
        $count = $this->periods->refundsDue();

        if ($count > 0) {
            $this->logger?->warning("aFinaSubscriptions: {$count} subscription period(s) wait for a refund; see afsub_periods.refund_status.");
        }

        return $count;
    }

    private function context(object $row): ExecutionContext
    {
        $connection = ($this->connections)()->get((string) $row->connection_id);

        return new ExecutionContext((string) $row->environment, $connection->id(), $connection->accountKey(), IntegrationEvent::newId(), self::ACTOR);
    }

    private function warn(string $step, \Throwable $e): void
    {
        // The class says what broke; messages may carry provider details.
        $this->logger?->warning("aFinaSubscriptions: the tick step {$step} failed with " . $e::class);
    }
}

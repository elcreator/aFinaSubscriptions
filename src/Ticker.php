<?php

namespace Elcreator\aFinaSubscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Subscriptions\InvoiceAllocation;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The scheduled pass (`afsub:tick`, every minute). It never charges and never ends billing on its own: it lets deadlines pass
 * (a grace window that ran out ends access only; the provider's own dunning ends the subscription), completes the
 * provider cancel of a manager's refund that the process stopped before asking, queues an operator mail per refund or
 * cancel that failed after access ended, reads back a
 * scheduled price change still shown after its time, settles periods that waited for their subscription, re-applies allocations
 * the kernel only reserved, hands due consent confirmations to listeners (counting those still undelivered) and purges
 * consent evidence and payer addresses past their retention. Each step is bounded and safe to repeat.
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
        private ?LoggerInterface $logger = null,
        private ?Mails $mails = null,
        private ?Refunds $refunds = null,
        private ?PayerAddresses $addresses = null,
    ) {
    }

    /** @return array<string, int> counts per step */
    public function run(int $limit = 100): array
    {
        $now = $this->clock->now();

        return [
            'expired' => $this->expire($now, $limit),
            'reconciled' => $this->reconcile($now, $limit),
            'settled' => $this->settleWaiting($limit),
            'reallocated' => $this->reallocate($limit),
            'announced' => $this->consents->announce(null, $limit),
            'unannounced' => $this->unannounced(),
            // Consent evidence is kept for the limitation period after the subscription ended (LB-SK-CIVIL-101, LB-EU-GDPR-5-1-CE).
            'purged' => $this->consents->purge(Time::addYears($now, -$this->settings->retentionYears), $limit),
            'addresses_purged' => $this->addresses?->purge(Time::addYears($now, -$this->settings->retentionYears), $limit) ?? 0,
            'cancels_resumed' => $this->step('resume_cancels', fn () => $this->refunds?->resumeCancels($limit) ?? 0),
            'cancel_resumes_failed' => $this->cancelResumesFailed(),
            'refunds_failed' => $this->step('settle_failures', fn () => $this->refunds?->settleFailures() ?? 0),
            'refund_lookups_failed' => $this->refundLookupsFailed(),
            'operator_alerts' => $this->step('operator_alerts', fn () => $this->mails?->alertOperator($limit) ?? 0),
            'mails_queued' => $this->mails?->schedule($limit) ?? 0,
            'mailed' => $this->mails?->deliver(null, null, $limit) ?? 0,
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

    /**
     * An allocation the kernel only reserved (the payment was not there yet): allocate() again applies it once the
     * payment is. Pages through the package's own periods, least recently tried first, because the kernel's held()
     * has neither a cursor nor a filter: unrelated held invoices could fill every page of it.
     */
    private function reallocate(int $limit): int
    {
        $count = 0;
        $invoices = ($this->invoices)();
        $periods = DB::table(PeriodSettler::TABLE)->where('status', PeriodSettler::ALLOCATED)->where('allocation', InvoiceAllocation::RESERVED)
            ->orderBy('updated_at')->orderBy('id')->limit($limit)->get();

        foreach ($periods as $period) {
            $changes = ['updated_at' => Carbon::now()];

            try {
                $allocation = $invoices->allocate((string) $period->connection_id, (string) $period->invoice_ref, (string) $period->order_source,
                    (string) $period->order_type, (string) $period->order_id);
                // Without a payment it is still only reserved, also when the kernel answers duplicate.
                $changes['allocation'] = $allocation->paymentId === null ? InvoiceAllocation::RESERVED : $allocation->status;
                $count += $allocation->status === InvoiceAllocation::APPLIED ? 1 : 0;
            } catch (\Throwable $e) {
                $this->warn('reallocate', $e);
            }

            // Tried: to the back of the queue, so one that stays reserved never blocks the others.
            DB::table(PeriodSettler::TABLE)->where('id', $period->id)->update($changes);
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

    /** Provider cancels the resume step skipped because they threw; each is asked again on the next tick. */
    private function cancelResumesFailed(): int
    {
        $count = $this->refunds?->resumeFailures() ?? 0;

        if ($count > 0) {
            $this->logger?->warning("aFinaSubscriptions: {$count} provider cancel(s) could not be resumed; they are asked again on the next tick.");
        }

        return $count;
    }

    /** Refunds the scan above could not read; a persistent one is warned of on every tick until it reads again. */
    private function refundLookupsFailed(): int
    {
        $count = $this->refunds?->lookupFailures() ?? 0;

        if ($count > 0) {
            $this->logger?->warning("aFinaSubscriptions: {$count} refund record(s) of aFina could not be read; their failures are not recorded yet.");
        }

        return $count;
    }

    private function context(object $row): ExecutionContext
    {
        $connection = ($this->connections)()->get((string) $row->connection_id);

        return new ExecutionContext((string) $row->environment, $connection->id(), $connection->accountKey(), IntegrationEvent::newId(), self::ACTOR);
    }

    /** A step that must not stop the rest of the pass, e.g. when aFina's refund records are not readable. */
    private function step(string $name, \Closure $run): int
    {
        try {
            return (int) $run();
        } catch (\Throwable $e) {
            $this->warn($name, $e);

            return 0;
        }
    }

    private function warn(string $step, \Throwable $e): void
    {
        // The class says what broke; messages may carry provider details.
        $this->logger?->warning("aFinaSubscriptions: the tick step {$step} failed with " . $e::class);
    }
}

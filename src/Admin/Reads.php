<?php

namespace Elcreator\aFinaSubscriptions\Admin;

use Carbon\Carbon;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Privacy\ReasonReviews;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Mask;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalReview;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow;
use Illuminate\Support\Facades\DB;

/**
 * What the manager module and the MCP tools show: plans, subscribers, one member's history and the health of the
 * subscriptions. Read only. Members appear by user id and a masked e-mail; provider customer data never.
 */
final class Reads
{
    public const PAGE_SIZE = 50;
    public const EXPIRING_DAYS = 7;

    /**
     * @param \Closure(): RefundQueries $refunds
     * @param \Closure(): Recipients $recipients
     */
    public function __construct(
        private PlanCatalog $plans,
        private PriceRefs $prices,
        private SubscriptionStore $store,
        private History $history,
        private Mails $mails,
        private Refunds $packageRefunds,
        private Consents $consents,
        private WithdrawalWindow $window,
        private Settings $settings,
        private Clock $clock,
        private \Closure $refunds,
        private \Closure $recipients,
        private ?Revocations $revocations = null,
        private ?PayerAddresses $addresses = null,
        private ?WithdrawalReview $withdrawals = null,
    ) {
    }

    /** @return list<array<string, mixed>> every plan with its provider price per environment */
    public function plans(): array
    {
        $out = [];

        foreach ($this->plans->all() as $plan) {
            $prices = [];

            foreach (['live', 'test'] as $environment) {
                $connection = $this->settings->connectionFor($environment);
                $prices[$environment] = $connection === null ? ($plan->priceRefs[$environment] ?? null) : $this->prices->priceOf($plan, $connection, $environment);
            }

            $out[] = [
                'code' => $plan->code,
                'title' => $plan->title,
                'level' => $plan->level,
                'interval' => $plan->interval,
                'amount_minor' => $plan->amountMinor,
                'currency' => $plan->currency,
                'sku' => $plan->sku,
                'price_refs' => $prices,
                'allowances' => $plan->allowances,
                'subscribers' => DB::table(SubscriptionStore::TABLE)->where('granted_plan_code', $plan->code)->whereIn('status', Status::ACCESS)->count(),
            ];
        }

        return $out;
    }

    /**
     * Subscriptions, newest first, filtered by status and environment.
     *
     * @param array{status?: string, environment?: string, user?: string, page?: int|string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function subscribers(array $filters = []): array
    {
        $query = DB::table(SubscriptionStore::TABLE)->whereNotNull('subscription_ref')
            ->when(in_array($filters['status'] ?? null, Status::ALL, true), static fn ($q) => $q->where('status', $filters['status']))
            ->when(in_array($filters['environment'] ?? null, ['live', 'test'], true), static fn ($q) => $q->where('environment', $filters['environment']))
            ->when(isset($filters['user']) && ctype_digit((string) $filters['user']), static fn ($q) => $q->where('local_user_id', (string) $filters['user']));
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, (int) ($filters['page'] ?? 1)));
        $rows = $query->orderByDesc('id')->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->get();

        return ['rows' => array_map(fn (object $row) => $this->summary($row), $rows->all()), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * One subscription: its state, its paid periods with their refunds, mails, withdrawal window and history.
     *
     * @return array<string, mixed>|null
     */
    public function member(string $subscriptionId): ?array
    {
        $row = $this->store->findByUuid($subscriptionId);

        if ($row === null) {
            return null;
        }

        $periods = DB::table(PeriodSettler::TABLE)->where('subscription_id', $row->id)->orderBy('id')->get();
        $package = collect($this->packageRefunds->forSubscription((int) $row->id))->keyBy('period_id');
        $paid = [];

        foreach ($periods as $period) {
            $kernel = in_array($period->status, PeriodSettler::ACCEPTED, true) ? ($this->refunds)()->forPayment((string) $period->payment_id) : [];
            $mine = $package->get($period->id);
            $paid[] = [
                'id' => (string) $period->uuid,
                'billing_reason' => (string) $period->billing_reason,
                'plan' => $period->plan_code,
                'period_start' => $period->period_start,
                'period_end' => $period->period_end,
                'amount_minor' => (int) $period->amount_minor,
                'currency' => (string) $period->currency,
                'paid_at' => (string) $period->paid_at,
                'status' => (string) $period->status,
                'attention' => $period->attention,
                'order' => $period->order_id === null ? null : ['source' => $period->order_source, 'type' => $period->order_type, 'id' => $period->order_id],
                'refunds' => array_map(static fn ($r) => ['status' => $r->status, 'amount_minor' => $r->amountMinor, 'currency' => $r->currency,
                    'origin' => $r->origin, 'at' => $r->createdAt?->format('Y-m-d\TH:i:s.v\Z'), 'error' => $r->errorCode], $kernel),
                'package_refund' => $mine === null ? null : ['kind' => $mine->kind, 'status' => $status = $this->packageRefunds->current($mine),
                    'amount_minor' => (int) $mine->amount_minor, 'failed_after_end' => $status === 'failed' && $mine->ended_access_at !== null,
                    'reason' => $mine->reason, 'actor' => $mine->actor_id, 'withdrawn_at' => $mine->withdrawn_at, 'provider_cancel' => $mine->provider_cancel,
                    'cancel' => match (true) {
                        in_array($mine->provider_cancel, Refunds::CANCEL_OPEN, true) => 'pending',
                        in_array($mine->provider_cancel, Refunds::CANCEL_FAILED, true) => 'failed',
                        Refunds::cancelUnrequested($mine, $row) => 'unrequested',
                        Refunds::cancelUncovered($mine, $row) => 'uncovered',
                        default => null,
                    }],
            ];
        }

        $mails = array_map(static fn ($m) => ['kind' => $m->kind, 'ref' => $m->ref, 'status' => $m->status, 'attempts' => (int) $m->attempts,
            'sent_at' => $m->sent_at, 'error' => $m->error], $this->mails->of((int) $row->id));
        $consent = $this->consents->forSubscription((int) $row->id);

        return $this->summary($row) + [
            'provider_status' => $row->provider_status,
            'current_period_start' => $row->current_period_start,
            'cancel_at_period_end' => (bool) $row->cancel_at_period_end,
            'pending_plan' => $row->pending_plan_code,
            'pending_effective_at' => $row->pending_effective_at,
            'pending_upgrade' => $row->pending_update_plan_code,
            'past_due_since' => $row->past_due_since,
            'revoked_at' => $row->revoked_at,
            'revoke_reason' => $row->revoke_reason,
            'attention' => $row->attention,
            'erasure_requested_at' => $row->erasure_requested_at,
            'erased_at' => $row->erased_at,
            'paid_periods' => $paid,
            'mails' => $mails,
            'consent' => $consent === null ? null : ['mode' => $consent['mode'], 'accepted_at' => $consent['accepted_at'], 'text_version' => $consent['text_version'],
                'period_days' => $consent['period_days']],
            'withdrawal' => $this->window->state($subscriptionId, null, false),
            'revocations' => array_map(static fn ($r) => ['id' => (string) $r->uuid, 'period_id' => (string) $periods->firstWhere('id', $r->period_id)?->uuid,
                'kind' => (string) $r->kind, 'source' => (string) $r->source, 'refunded_minor' => (int) $r->refunded_minor,
                'currency' => (string) $periods->firstWhere('id', $r->period_id)?->currency, 'proposed' => (int) $r->proposed,
                'revoke' => $r->revoke === null ? null : (int) $r->revoke, 'status' => (string) $r->status, 'actor' => $r->actor_id, 'reason' => $r->reason,
                'decided_at' => $r->decided_at], $this->revocations?->forSubscription((int) $row->id) ?? []),
            'revoke_preview' => $this->revokePreview($periods),
            'timeline' => $this->timeline($row, $periods->all(), $mails),
        ];
    }

    /**
     * Past-due subscriptions and those whose access ends within $days: canceled ones at their period end, those in
     * grace at its end. Plus what waits for an operator.
     *
     * @return array<string, mixed>
     */
    public function health(int $days = self::EXPIRING_DAYS, ?string $environment = null, int $reasonsPage = 1): array
    {
        $now = $this->clock->now();
        $until = Time::addDays($now, max(1, min(90, $days)));
        $base = static fn () => DB::table(SubscriptionStore::TABLE)->whereNotNull('subscription_ref')
            ->when($environment !== null, static fn ($q) => $q->where('environment', $environment));
        $counts = $base()->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->map(static fn ($n) => (int) $n)->all();
        $pastDue = $base()->whereIn('status', Status::DUNNING)->orderBy('grace_until')->limit(self::PAGE_SIZE)->get();
        $expiring = $base()->where(static function ($q) use ($now, $until) {
            $q->where(static fn ($c) => $c->where('status', Status::CANCELED)->whereNotNull('current_period_end')->where('current_period_end', '>', $now)
                ->where('current_period_end', '<=', $until))
                ->orWhere(static fn ($c) => $c->where('status', Status::GRACE)->whereNotNull('grace_until')->where('grace_until', '>', $now)
                    ->where('grace_until', '<=', $until));
        })->orderByRaw('case when status = ? then grace_until else current_period_end end', [Status::GRACE])->orderBy('id')->limit(self::PAGE_SIZE)->get();

        return [
            'at' => $now,
            'days' => max(1, min(90, $days)),
            'counts' => $counts,
            'past_due' => array_map(fn ($row) => $this->summary($row), $pastDue->all()),
            'expiring' => array_map(fn ($row) => $this->summary($row), $expiring->all()),
            'unannounced_consents' => $this->consents->unannounced(),
            'failing_mails' => $this->mails->failing(),
            'open_refunds' => $this->openRefunds(),
            'awaiting_credit_decisions' => $this->revocations?->awaitingCount() ?? 0,
            // Subject erasures that wait for a subscription to stop billing (docs/privacy.md).
            'erasure_requests' => array_map(fn ($row) => $this->summary($row), DB::table(SubscriptionStore::TABLE)
                ->whereNotNull('erasure_requested_at')->whereNull('erased_at')->when($environment !== null, static fn ($q) => $q->where('environment', $environment))
                ->orderBy('erasure_requested_at')->orderBy('id')->limit(self::PAGE_SIZE)->get()->all()),
            'reason_reviews' => $this->reasonReviews(false, $environment, $reasonsPage),
            'payer_addresses' => $this->payerAddresses($environment),
            'withdrawal_holidays' => $this->withdrawalHolidays($environment),
        ];
    }

    /**
     * Public holiday lists missing for the withdrawal periods that may still run (WithdrawalReview::holidays()).
     *
     * @return array{seller_country: ?string, missing_lists: list<string>, unknown_buyers: int, invalid: list<string>}|null
     */
    public function withdrawalHolidays(?string $environment = null): ?array
    {
        return $this->withdrawals?->holidays($environment);
    }

    /**
     * Whether aFina requires the payer's address, and how many of the newest subscriptions were opened without one.
     *
     * @return array{required: bool, newest: int, incomplete: int, missing: array<string, int>}|null null with an aFina without the rule
     */
    public function payerAddresses(?string $environment = null): ?array
    {
        return $this->addresses?->health($environment);
    }

    /**
     * Staff free-text reasons an erasure marked for review, oldest mark first, until an operator clears them, one page
     * at a time. The count is of all (of the environment, when given); the text is read only for the module page.
     *
     * @return array{count: int, page: int, pages: int, items: list<array{location: string, id: int, subscription_id: int, marked_at: string, reason?: string}>}
     */
    public function reasonReviews(bool $withText = true, ?string $environment = null, int $page = 1): array
    {
        $query = static fn (string $table) => DB::table($table)->whereNotNull('reason_review_at')
            ->when($environment !== null, static fn ($q) => $q->whereIn('subscription_id', DB::table(SubscriptionStore::TABLE)->select('id')->where('environment', $environment)));
        $count = 0;

        foreach (ReasonReviews::TABLES as $table) {
            $count += $query($table)->count();
        }

        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $items = [];

        // Each table contributes at most the rows up to the end of the wanted page; the merge picks the page.
        foreach (ReasonReviews::TABLES as $table) {
            foreach ($query($table)->orderBy('reason_review_at')->orderBy('id')->limit($page * self::PAGE_SIZE)->get() as $row) {
                $items[] = ['location' => $table, 'id' => (int) $row->id, 'subscription_id' => (int) $row->subscription_id, 'marked_at' => (string) $row->reason_review_at]
                    + ($withText ? ['reason' => (string) $row->reason] : []);
            }
        }

        usort($items, static fn (array $a, array $b): int => [$a['marked_at'], $a['location'], $a['id']] <=> [$b['marked_at'], $b['location'], $b['id']]);

        return ['count' => $count, 'page' => $page, 'pages' => $pages, 'items' => array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)];
    }

    /**
     * What "refund last invoice and end now" would propose to take back per allowance kind: the whole period refunded.
     *
     * @param \Illuminate\Support\Collection<int, object> $periods
     * @return array<string, array{proposed: int, quantity: int}>
     */
    private function revokePreview(\Illuminate\Support\Collection $periods): array
    {
        $last = $periods->filter(static fn ($p) => $p->status === PeriodSettler::ALLOCATED && (int) $p->amount_minor > 0)
            ->sortBy(static fn ($p) => ($p->period_start ?? $p->paid_at) . sprintf('|%020d', $p->id))->last();

        return $last === null || $this->revocations === null ? [] : $this->revocations->preview($last, (int) $last->amount_minor);
    }

    /**
     * Package refunds not settled yet, as the kernel sees them now; those that failed after they ended access (failed:
     * no access and no money back); and those whose provider cancel is not confirmed yet (cancel_pending) or did not go
     * through (cancel_failed), or was never asked because the process stopped after access ended (cancel_unrequested,
     * asked by the next tick): the member has no access but may still be billed. Each waits for a retry.
     *
     * @return array{count: int, failed: int, cancel_pending: int, cancel_failed: int, cancel_unrequested: int}
     */
    private function openRefunds(): array
    {
        $open = 0;
        $failed = 0;

        DB::table(Refunds::TABLE)->whereIn('status', [Refunds::INTENT, 'requested', 'pending', 'unknown', 'failed'])->chunkById(self::PAGE_SIZE,
            function ($refunds) use (&$open, &$failed) {
                foreach ($refunds as $refund) {
                    $status = $this->packageRefunds->current($refund);
                    $open += in_array($status, Refunds::SETTLED, true) ? 0 : 1;
                    $failed += $status === 'failed' && $refund->ended_access_at !== null ? 1 : 0;
                }
            });

        return ['count' => $open, 'failed' => $failed, 'cancel_pending' => DB::table(Refunds::TABLE)->whereIn('provider_cancel', Refunds::CANCEL_OPEN)->count(),
            'cancel_failed' => DB::table(Refunds::TABLE)->whereIn('provider_cancel', Refunds::CANCEL_FAILED)->count(),
            'cancel_unrequested' => Refunds::unrequestedCancels()->count()];
    }

    /** @return array<string, mixed> */
    private function summary(object $row): array
    {
        $plan = $this->plans->get($row->granted_plan_code ?? $row->plan_code);

        return [
            'id' => (string) $row->uuid,
            'environment' => (string) $row->environment,
            'user_id' => (string) $row->local_user_id,
            'email' => Mask::email($this->email($row)),
            'plan' => $row->plan_code,
            'plan_title' => $plan?->title,
            'level' => Status::grantsAccess((string) $row->status) ? $plan?->level : null,
            'status' => (string) $row->status,
            'current_period_end' => $row->current_period_end,
            'grace_until' => in_array($row->status, Status::DUNNING, true) ? $row->grace_until : null,
            'ended_at' => $row->ended_at,
            'access_until' => match ((string) $row->status) {
                Status::CANCELED => $row->current_period_end,
                Status::PAST_DUE, Status::GRACE => $row->grace_until,
                Status::ACTIVE => $row->covered_until,
                default => null,
            },
        ];
    }

    private function email(object $row): ?string
    {
        try {
            return ($this->recipients)()->email((string) $row->environment, (string) $row->local_user_id);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Everything that happened to the subscription, oldest first: opened, paid periods, history entries, refunds and
     * mails sent.
     *
     * @param list<object> $periods
     * @param list<array<string, mixed>> $mails
     * @return list<array{at: string, kind: string, detail: array<string, mixed>}>
     */
    private function timeline(object $row, array $periods, array $mails): array
    {
        $events = [['at' => Time::canonical($this->consents->forSubscription((int) $row->id)['accepted_at'] ?? null) ?? '', 'kind' => 'opened',
            'detail' => ['plan' => $row->plan_code]]];

        foreach ($periods as $period) {
            $events[] = ['at' => (string) $period->paid_at, 'kind' => 'paid', 'detail' => ['billing_reason' => $period->billing_reason, 'plan' => $period->plan_code,
                'amount_minor' => (int) $period->amount_minor, 'currency' => $period->currency, 'status' => $period->status]];
        }

        // A refund comes before the revoke it causes, which carries the same time.
        foreach ($this->packageRefunds->forSubscription((int) $row->id) as $refund) {
            $events[] = ['at' => Carbon::parse((string) $refund->created_at)->utc()->format('Y-m-d\TH:i:s.v\Z'), 'kind' => 'refund', 'detail' => ['kind' => $refund->kind,
                'status' => $refund->status, 'amount_minor' => (int) $refund->amount_minor, 'currency' => $refund->currency, 'reason' => $refund->reason,
                'withdrawn_at' => $refund->withdrawn_at]];
        }

        foreach ($this->history->of((int) $row->id) as $entry) {
            $events[] = ['at' => (string) $entry->at, 'kind' => (string) $entry->kind, 'detail' => array_filter(['from' => $entry->from, 'to' => $entry->to,
                'actor' => $entry->actor_id], static fn ($v) => $v !== null)];
        }

        foreach ($mails as $mail) {
            if ($mail['sent_at'] !== null) {
                $events[] = ['at' => (string) $mail['sent_at'], 'kind' => 'mail', 'detail' => ['mail' => $mail['kind']]];
            }
        }

        usort($events, static fn ($a, $b) => strcmp($a['at'], $b['at']));

        return array_values(array_filter($events, static fn ($e) => $e['at'] !== ''));
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaSubscriptions\Events\RevocationContract;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Subscriptions\ErasedMeanwhile;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a refund of a paid period takes back of its allowance (afsub_revocations): one row per aFina refund and
 * granted allowance. The package proposes floor(quantity x share of the period's price refunded so far), less what
 * earlier refunds of it took or propose, rounded in the customer's favour; a manager decides the number. Nothing is
 * taken back on its own: a refund made outside this package (the provider's dashboard, an approved refund request)
 * waits for the manager's decision. A decision above 0 publishes AllowanceRevoked once, numbered per allowance.
 */
final class Revocations
{
    public const TABLE = 'afsub_revocations';

    public const AWAITING = 'awaiting';
    public const DECIDED = 'decided';

    /** Refunds sent by this package (module, MCP, an approved withdrawal), or any other. */
    public const PACKAGE = 'package';
    public const OUTSIDE = 'outside';

    public function __construct(private SubscriptionStore $store, private EventPublisher $publisher)
    {
    }

    /**
     * Records a confirmed refund of the period once per allowance; with $decision (kind => units) decides it at once.
     * A repeat adds nothing; a decision given later decides rows still awaiting.
     *
     * @param array<string, int>|null $decision
     * @return list<object> the rows of the refund
     * @throws ErasedMeanwhile
     */
    public function observe(string $refundId, object $period, int $refundedMinor, string $source, ?array $decision, string $actor, string $reason,
        string $at): array
    {
        return DB::transaction(function () use ($refundId, $period, $refundedMinor, $source, $decision, $actor, $reason, $at) {
            $this->store->lockLive((int) $period->subscription_id);
            $now = Carbon::now();

            foreach ($this->grants((int) $period->id) as $grant) {
                DB::table(self::TABLE)->insertOrIgnore([
                    'uuid' => (string) Str::uuid(),
                    'subscription_id' => (int) $period->subscription_id,
                    'period_id' => (int) $period->id,
                    'allowance_id' => (string) $grant->allowance_id,
                    'kind' => (string) $grant->kind,
                    'refund_id' => substr($refundId, 0, 36),
                    'source' => $source,
                    'refunded_minor' => $refundedMinor,
                    'proposed' => $this->propose($grant, $period, $refundedMinor, $refundId),
                    'status' => self::AWAITING,
                    'observed_at' => $at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($decision !== null) {
                foreach ($this->forRefund($refundId) as $row) {
                    if ($row->status !== self::AWAITING) {
                        continue;
                    }

                    try {
                        $this->decideRow($row, (int) ($decision[$row->kind] ?? $row->proposed), $actor, $reason, $at);
                    } catch (SubscriptionRefused) {
                        // Another decision took part of it meanwhile: this one waits for the manager instead.
                    }
                }
            }

            return $this->forRefund($refundId);
        }, 3);
    }

    /**
     * The manager's decision on a row awaiting it: 0 to what is left of the allowance after earlier decisions.
     *
     * @throws SubscriptionRefused
     */
    public function decide(string $uuid, int $revoke, string $actor, string $reason, string $at): object
    {
        return DB::transaction(function () use ($uuid, $revoke, $actor, $reason, $at) {
            $found = DB::table(self::TABLE)->where('uuid', $uuid)->first() ?? throw new SubscriptionRefused('nothing_to_revoke');
            try {
                $this->store->lockLive((int) $found->subscription_id);
            } catch (ErasedMeanwhile) {
                throw new SubscriptionRefused('erased');
            }

            $row = DB::table(self::TABLE)->where('id', $found->id)->first();

            if ($row->status !== self::AWAITING) {
                throw new SubscriptionRefused('revocation_decided');
            }

            return $this->decideRow($row, $revoke, $actor, $reason, $at);
        }, 3);
    }

    /**
     * What a refund of $refundMinor now would propose per kind, for the refund form.
     *
     * @return array<string, array{proposed: int, quantity: int}>
     */
    public function preview(object $period, int $refundMinor): array
    {
        $out = [];

        foreach ($this->grants((int) $period->id) as $grant) {
            $out[(string) $grant->kind] = ['proposed' => $this->propose($grant, $period, $refundMinor, null), 'quantity' => (int) $grant->quantity];
        }

        return $out;
    }

    /** @return list<object> rows of a subscription, newest first */
    public function forSubscription(int $subscriptionId): array
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->orderByDesc('id')->get()->all();
    }

    /** @return list<object> */
    public function forRefund(string $refundId): array
    {
        return DB::table(self::TABLE)->where('refund_id', $refundId)->orderBy('id')->get()->all();
    }

    /** What is left to take back of a period's allowance of $kind after the decisions so far; null without such a grant. */
    public static function left(int $periodId, string $kind): ?int
    {
        $grant = DB::table(PeriodSettler::GRANTS)->where('period_id', $periodId)->where('kind', $kind)->first();

        return $grant === null ? null : (int) $grant->quantity - (int) DB::table(self::TABLE)->where('allowance_id', $grant->allowance_id)
            ->where('status', self::DECIDED)->sum('revoke');
    }

    public function awaitingCount(): int
    {
        return DB::table(self::TABLE)->where('status', self::AWAITING)->count();
    }

    /** @return list<object> the grants of a period */
    private function grants(int $periodId): array
    {
        return DB::table(PeriodSettler::GRANTS)->where('period_id', $periodId)->orderBy('id')->get()->all();
    }

    /**
     * floor(quantity x refunded so far / price) less what the allowance's other refunds take or propose; never
     * below 0 nor above what is left.
     */
    private function propose(object $grant, object $period, int $refundedMinor, ?string $refundId): int
    {
        $price = (int) $period->amount_minor;

        if ($price <= 0) {
            return 0;
        }

        $others = DB::table(self::TABLE)->where('allowance_id', $grant->allowance_id)
            ->when($refundId !== null, static fn ($q) => $q->where('refund_id', '<>', $refundId))->get();
        $refunded = min($price, $others->sum('refunded_minor') + $refundedMinor);
        $taken = (int) $others->sum(static fn ($r) => $r->revoke ?? $r->proposed);
        $quantity = (int) $grant->quantity;

        return max(0, min($quantity - $taken, intdiv($quantity * $refunded, $price) - $taken));
    }

    private function decideRow(object $row, int $revoke, string $actor, string $reason, string $at): object
    {
        $grant = DB::table(PeriodSettler::GRANTS)->where('allowance_id', $row->allowance_id)->first();
        $taken = (int) DB::table(self::TABLE)->where('allowance_id', $row->allowance_id)->where('status', self::DECIDED)->sum('revoke');

        if ($grant === null || $revoke < 0 || $revoke > (int) $grant->quantity - $taken) {
            throw new SubscriptionRefused('revoke_out_of_range');
        }

        $changes = ['status' => self::DECIDED, 'revoke' => $revoke, 'actor_id' => substr($actor, 0, 64), 'reason' => mb_substr($reason, 0, 255),
            'decided_at' => $at, 'updated_at' => Carbon::now()];

        if ($revoke > 0) {
            $period = DB::table(PeriodSettler::TABLE)->where('id', $row->period_id)->first();
            $subscription = $this->store->find((int) $row->subscription_id);
            $revision = DB::table(self::TABLE)->where('allowance_id', $row->allowance_id)->where('status', self::DECIDED)->where('revoke', '>', 0)->count() + 1;
            $event = RevocationContract::event([
                'allowance_id' => (string) $row->allowance_id,
                'environment' => (string) $subscription->environment,
                'local_user_id' => (string) $subscription->local_user_id,
                'allowance' => (string) $row->kind,
                'period_start' => (string) $period->period_start,
                'period_end' => (string) $period->period_end,
                'revoke' => $revoke,
                'proposed' => (int) $row->proposed,
                'actor' => substr($actor, 0, 64),
                'reason' => $reason === '' ? null : mb_substr($reason, 0, 255),
                'revision' => $revision,
                'subscription_id' => (string) $subscription->uuid,
                'refund_id' => (string) $row->refund_id,
            ], (string) $subscription->uuid, (string) $subscription->connection_id, Timestamp::format(Carbon::parse($at)), 'revoke:' . $row->uuid);
            $changes += ['revision' => $revision, 'event_id' => $event->event_id];
            $this->publisher->publish($event);
        }

        DB::table(self::TABLE)->where('id', $row->id)->update($changes);

        return DB::table(self::TABLE)->where('id', $row->id)->first();
    }
}

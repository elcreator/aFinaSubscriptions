<?php

namespace Elcreator\aFinaSubscriptions\Members;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Illuminate\Support\Facades\DB;

/**
 * A member's level from subscriptions (afsub_members): the highest level paid for among their subscriptions that
 * give access, and whether that access hangs on a grace period. sync() publishes MembershipLevelChanged when either
 * changes, or the plan or subscription that gives the level does (e.g. monthly to yearly of one level), numbered by
 * the member's own revision, in the caller's transaction.
 *
 * The member row is the first lock of every write about a subscriber; subscription rows come after it.
 */
final class Members
{
    public const TABLE = 'afsub_members';

    public function __construct(private PlanCatalog $plans, private SubscriptionStore $subscriptions, private EventPublisher $publisher)
    {
    }

    /** Locks the member row, creating it first, so concurrent writers about one member serialize on it. */
    public function lock(string $environment, string $userId): object
    {
        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(['environment' => $environment, 'local_user_id' => $userId, 'level' => null, 'past_due' => false,
            'revision' => 0, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table(self::TABLE)->where('environment', $environment)->where('local_user_id', $userId)->lockForUpdate()->first();
    }

    /** The stored level of a member, or null. */
    public function level(string $environment, string $userId): ?string
    {
        $level = DB::table(self::TABLE)->where('environment', $environment)->where('local_user_id', $userId)->value('level');

        return $level === null ? null : (string) $level;
    }

    /**
     * Stores the granting plan of members from before it was stored (R03 migration), so their first plan change
     * after it is told. A member whose level no longer matches is left to sync().
     *
     * @return int members backfilled
     */
    public function backfillPlans(): int
    {
        $count = 0;

        foreach (DB::table(self::TABLE)->whereNotNull('level')->whereNull('plan_code')->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$count) {
                $member = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

                if ($member === null || $member->plan_code !== null) {
                    return;
                }

                [$level, , $source] = $this->compute((string) $member->environment, (string) $member->local_user_id);

                if ($source !== null && $level === $member->level) {
                    $count += DB::table(self::TABLE)->where('id', $id)->update(['plan_code' => $source->granted_plan_code,
                        'subscription_uuid' => $source->uuid, 'updated_at' => Carbon::now()]);
                }
            });
        }

        return $count;
    }

    /**
     * Recomputes the member locked as $member and publishes a change.
     *
     * @param string $changedAt provider time of the fact, or the deadline that passed
     * @param object|null $cause the subscription row whose change triggered this, for the reason and the payload
     * @return bool whether MembershipLevelChanged was published
     */
    public function sync(object $member, string $changedAt, ?object $cause = null, ?string $causationId = null): bool
    {
        [$level, $pastDue, $source] = $this->compute((string) $member->environment, (string) $member->local_user_id);
        $previous = $member->level === null ? null : (string) $member->level;
        $plan = $source?->granted_plan_code;
        $granting = $source?->uuid;
        $same = $level === $previous && $pastDue === (bool) $member->past_due;

        // A row from before the plan was stored only learns it: nothing changed for the member.
        if ($same && $member->plan_code === null && $plan !== null) {
            DB::table(self::TABLE)->where('id', $member->id)->update(['plan_code' => $plan, 'subscription_uuid' => $granting, 'updated_at' => Carbon::now()]);

            return false;
        }

        if ($same && $plan === $member->plan_code && $granting === $member->subscription_uuid) {
            return false;
        }

        $revision = (int) $member->revision + 1;
        $about = $source ?? $cause;
        $event = MembershipContract::event([
            'local_user_id' => (string) $member->local_user_id,
            'environment' => (string) $member->environment,
            'level' => $level,
            'previous_level' => $previous,
            'past_due' => $pastDue,
            'reason' => $same ? MembershipContract::PLAN_CHANGED : $this->reason($previous, $level, $pastDue, $cause),
            'revision' => $revision,
            'changed_at' => $changedAt,
            'subscription_id' => $about?->uuid,
            'plan_code' => $about?->granted_plan_code ?? $about?->plan_code,
            'access_until' => $source === null ? null : self::accessUntil($source),
        ], $causationId);

        DB::table(self::TABLE)->where('id', $member->id)->update(['level' => $level, 'past_due' => $pastDue, 'revision' => $revision,
            'plan_code' => $plan, 'subscription_uuid' => $granting, 'updated_at' => Carbon::now()]);
        $this->publisher->publish($event);

        return true;
    }

    /**
     * The level, the payment flag and the subscription that gives the level. Reads the member's subscriptions
     * under lock: the member row is held, so this never waits on a writer that holds a subscription.
     *
     * @return array{0: ?string, 1: bool, 2: ?object}
     */
    private function compute(string $environment, string $userId): array
    {
        $best = null;
        $rank = 0;

        foreach ($this->subscriptions->forUser($environment, $userId, true) as $row) {
            // The level paid for, which with upgrade.grant_on = paid may lag behind the provider's plan.
            $plan = $this->plans->get($row->granted_plan_code);

            if ($plan === null || !Status::grantsAccess((string) $row->status)) {
                continue;
            }

            $r = $this->plans->rank($plan->level);

            // A paying subscription outranks one in dunning at the same level.
            if ($r > $rank || ($r === $rank && $best !== null && in_array($best->status, Status::DUNNING, true) && !in_array($row->status, Status::DUNNING, true))) {
                [$best, $rank] = [$row, $r];
            }
        }

        if ($best === null) {
            return [null, false, null];
        }

        return [$this->plans->get($best->granted_plan_code)->level, in_array($best->status, Status::DUNNING, true), $best];
    }

    private function reason(?string $previous, ?string $level, bool $pastDue, ?object $cause): string
    {
        if ($previous === null && $level !== null) {
            return MembershipContract::SUBSCRIBED;
        }

        if ($level === null) {
            return $cause !== null && $cause->grace_until !== null && $cause->ended_at === $cause->grace_until
                ? MembershipContract::GRACE_EXPIRED : MembershipContract::ENDED;
        }

        $diff = $this->plans->rank($level) <=> $this->plans->rank($previous);

        return match (true) {
            $diff > 0 => MembershipContract::UPGRADED,
            $diff < 0 => MembershipContract::DOWNGRADED,
            $pastDue => MembershipContract::PAST_DUE,
            default => MembershipContract::RECOVERED,
        };
    }

    private static function accessUntil(object $row): ?string
    {
        return match ((string) $row->status) {
            Status::CANCELED => $row->current_period_end,
            Status::PAST_DUE, Status::GRACE => $row->grace_until,
            default => null,
        };
    }
}

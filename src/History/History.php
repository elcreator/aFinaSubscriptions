<?php

namespace Elcreator\aFinaSubscriptions\History;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Append-only history of a subscription (afsub_history): what its periods, refunds and mails do not already tell.
 * Written in the transaction of the change, with the provider time of the fact. No personal data.
 */
final class History
{
    public const TABLE = 'afsub_history';

    public const STATUS = 'status';
    public const PLAN = 'plan';
    public const FAILED = 'failed';
    public const REVOKED = 'revoked';
    /** The member withdrew with nothing left to refund; `to` holds the period. */
    public const WITHDRAWAL = 'withdrawal';
    /** The member asked to withdraw after the period was over and was refused; the first time only. */
    public const WITHDRAWAL_LATE = 'withdrawal_late';

    /** @return int the id of the entry */
    public function record(int $subscriptionId, string $at, string $kind, ?string $from = null, ?string $to = null, ?string $actorId = null): int
    {
        $now = Carbon::now();

        return (int) DB::table(self::TABLE)->insertGetId([
            'subscription_id' => $subscriptionId,
            'at' => $at,
            'kind' => $kind,
            'from' => $from === null ? null : substr($from, 0, 64),
            'to' => $to === null ? null : substr($to, 0, 64),
            'actor_id' => $actorId === null ? null : substr($actorId, 0, 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return list<object> oldest first */
    public function of(int $subscriptionId): array
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->orderBy('at')->orderBy('id')->get()->all();
    }
}

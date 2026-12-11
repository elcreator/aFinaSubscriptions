<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFinaSubscriptions\State\Facts;
use Illuminate\Support\Facades\DB;

/**
 * Rows of afsub_subscriptions. Writers lock the member row first (Members::lock), then the subscription rows, and
 * write with update(), which also checks the row revision they read, so a change between read and write fails
 * instead of being lost.
 */
final class SubscriptionStore
{
    public const TABLE = 'afsub_subscriptions';

    public function find(int $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    public function findByUuid(string $uuid): ?object
    {
        return DB::table(self::TABLE)->where('uuid', $uuid)->first();
    }

    public function findByRef(string $connectionId, string $subscriptionRef): ?object
    {
        return DB::table(self::TABLE)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)->first();
    }

    /** The row of a kernel event: by provider subscription, else by the local reference passed at checkout. */
    public function resolve(string $connectionId, string $subscriptionRef, ?string $localRef): ?object
    {
        $row = $this->findByRef($connectionId, $subscriptionRef);

        if ($row !== null || $localRef === null || !preg_match('/^[0-9a-f-]{36}$/D', $localRef)) {
            return $row;
        }

        return $this->findByUuid($localRef);
    }

    public function lock(int $id): object
    {
        return DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first()
            ?? throw new ConcurrentChange("Subscription {$id} is gone.");
    }

    /**
     * Locks the row and refuses it once erased for a data subject: every writer of a subscription's effects goes
     * through this lock, which the erasure holds while it decides, so an effect lands either before it or never.
     *
     * @throws ErasedMeanwhile
     */
    public function lockLive(int $id): object
    {
        $row = $this->lock($id);

        return $row->erased_at === null ? $row : throw new ErasedMeanwhile("Subscription {$id} is erased.");
    }

    /** @return list<object> */
    public function forUser(string $environment, string $userId, bool $lock = false): array
    {
        return DB::table(self::TABLE)->where('environment', $environment)->where('local_user_id', $userId)->orderBy('id')
            ->when($lock, static fn ($q) => $q->lockForUpdate())->get()->all();
    }

    /**
     * Writes $changes over the row read as $row, raising its revision. Returns the row as written.
     *
     * @param array<string, mixed> $changes
     */
    public function update(object $row, array $changes): object
    {
        $changes = array_diff_key($changes, ['id' => 1, 'uuid' => 1, 'revision' => 1, 'created_at' => 1]);

        foreach ($changes as $column => $value) {
            $value = is_bool($value) ? (int) $value : $value;
            $changes[$column] = $value;
            $stored = property_exists($row, $column) ? $row->$column : false;

            // Drivers return numbers as int or string: compare as text, null only with null.
            if ($stored !== false && ($stored === null ? $value === null : $value !== null && (string) $stored === (string) $value)) {
                unset($changes[$column]);
            }
        }

        if ($changes === []) {
            return $row;
        }

        $revision = (int) $row->revision + 1;
        $written = DB::table(self::TABLE)->where('id', $row->id)->where('revision', $row->revision)
            ->update($changes + ['revision' => $revision, 'updated_at' => Carbon::now()]);

        if ($written !== 1) {
            throw new ConcurrentChange("Subscription {$row->id} changed meanwhile.");
        }

        $next = clone $row;

        foreach ($changes as $column => $value) {
            $next->$column = $value;
        }

        $next->revision = $revision;

        return $next;
    }

    /**
     * @param bool $paid whether an accepted period exists (PeriodSettler::coverage)
     * @param string|null $paidThrough until when accepted periods pay for access
     */
    public static function facts(object $row, bool $paid, ?string $paidThrough): Facts
    {
        return new Facts(
            $row->provider_status,
            $paid,
            (bool) $row->cancel_at_period_end,
            $row->current_period_end,
            $row->canceled_at,
            $row->observed_at,
            $row->past_due_since,
            $row->grace_until,
            $paidThrough,
            $row->revoked_at ?? null,
        );
    }
}

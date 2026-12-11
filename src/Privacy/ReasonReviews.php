<?php

namespace Elcreator\aFinaSubscriptions\Privacy;

use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff free-text reasons that an erasure marked for review (`reason_review_at`). The mark stays on the row, so the
 * operator finds it after the subscription is unlinked; clearing blanks the reason and the mark (docs/privacy.md).
 */
final class ReasonReviews
{
    /** Tables with a staff-written free-text `reason`, left unchanged by an erasure. */
    public const TABLES = [Refunds::TABLE, Revocations::TABLE];

    /** The history kind of a cleared reason. */
    public const CLEARED = 'reason_cleared';

    public function __construct(private Clock $clock, private History $history)
    {
    }

    /**
     * Marks the rows that hold a reason; a row marked earlier keeps its first time.
     *
     * @param list<int> $ids
     */
    public static function mark(string $table, array $ids, string $at): void
    {
        DB::table($table)->whereIn('id', $ids)->whereNull('reason_review_at')->update(['reason_review_at' => $at]);
    }

    /** @throws SubscriptionRefused `reason_not_marked` when the row is not marked for review */
    public function clear(string $table, int $id, string $actor): void
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new SubscriptionRefused('reason_not_marked');
        }

        DB::transaction(function () use ($table, $id, $actor): void {
            $row = DB::table($table)->where('id', $id)->whereNotNull('reason_review_at')->lockForUpdate()->first() ?? throw new SubscriptionRefused('reason_not_marked');

            // The refund's reason cannot be null; a credit decision's can.
            DB::table($table)->where('id', $id)->update(['reason' => $table === Refunds::TABLE ? '' : null, 'reason_review_at' => null, 'updated_at' => Carbon::now()]);
            $this->history->record((int) $row->subscription_id, $this->clock->now(), self::CLEARED, null, substr($table . ':' . $id, 0, 64), $actor);
        }, 3);
    }
}

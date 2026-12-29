<?php

namespace Elcreator\aFinaSubscriptions\Privacy;

use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Events\UserId;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\Checkouts;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;

/**
 * The rows of one web user (data subject) in this package's tables, found by the exact `local_user_id`. Erasure
 * unlinks a subscription that no longer bills and keeps its payment records without the user; a subscription that
 * may still bill or has a refund in flight is left as it is and listed for review (docs/privacy.md).
 */
final class SubjectData
{
    /** Written in place of the user id of an erased subscription: never a valid user id, so no event can carry it. */
    public const ERASED_USER = 'erased';
    /** Written in place of the member's own actor id (`member:<id>`) in the history of an erased subscription. */
    public const ERASED_ACTOR = 'member:erased';

    public const NOT_ENDED = 'subscription_not_ended';
    public const PROVIDER_BILLING = 'provider_not_canceled';
    public const OPEN_CHECKOUT = 'checkout_open';
    public const REFUND_OPEN = 'refund_open';
    public const CREDIT_DECISION = 'credit_decision_awaiting';
    /** A free-text reason written by staff on a record that stays; it may name the member. */
    public const STAFF_TEXT = 'free_text_reason';

    /** Tables linked to a subscription by `subscription_id`. */
    private const LINKED = [PeriodSettler::TABLE, PeriodSettler::GRANTS, Refunds::TABLE, Revocations::TABLE, Mails::TABLE, History::TABLE, Checkouts::CALLS, PayerAddresses::TABLE];

    private const FAILURES = 'afsub_failures';

    /** Local refund statuses whose kernel refund may still change. */
    private const REFUND_OPEN_STATUSES = [Refunds::INTENT, 'requested', 'pending', 'unknown'];

    /**
     * @param (\Closure(string, string): void)|null $expireCheckouts expires the user's payable checkout sessions at the provider, given the user and actor
     * @param (\Closure(string): int)|null $forgetMails removes the user's address from aFina's records of sent mails and tells how many it changed
     */
    public function __construct(private Clock $clock, private ?\Closure $expireCheckouts = null, private ?\Closure $forgetMails = null)
    {
    }

    /** The user id as this package stores it, or null when the value is none. */
    public static function userId(mixed $value): ?string
    {
        $value = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);

        return $value !== null && UserId::valid($value) ? $value : null;
    }

    /** @return array<string, int> rows held per table, only tables that hold any */
    public function find(string $userId): array
    {
        return array_filter(array_map('count', $this->rows($userId)));
    }

    /**
     * The subscriptions an erasure would leave for review now, and why; nothing is changed.
     *
     * @return list<array{location: string, id: int, reason: string}>
     */
    public function review(string $userId): array
    {
        $now = $this->clock->now();
        $review = [];
        $erasable = [];

        foreach (DB::table(SubscriptionStore::TABLE)->where('local_user_id', $userId)->whereNull('erased_at')->orderBy('id')->get() as $row) {
            if (($blocker = $this->blocker($row, $now)) !== null) {
                $review[] = ['location' => SubscriptionStore::TABLE, 'id' => (int) $row->id, 'reason' => $blocker];
            } else {
                $erasable[] = (int) $row->id;
            }
        }

        return [...$review, ...$this->staffText($erasable)];
    }

    /** @return array<string, list<array<string, mixed>>> the rows per table; actor ids of other people are left out */
    public function export(string $userId): array
    {
        $own = 'member:' . $userId;
        $export = [];

        foreach (array_filter($this->rows($userId)) as $table => $rows) {
            $export[$table] = array_map(static function (object $row) use ($own): array {
                $row = (array) $row;

                if (array_key_exists('actor_id', $row) && $row['actor_id'] !== $own) {
                    $row['actor_id'] = null;
                }

                return $row;
            }, $rows);
        }

        return $export;
    }

    /**
     * Erases what may be erased now and marks the rest as asked for. The returned count is of rows changed or deleted.
     *
     * @return array{erased: int, needs_review: list<array{location: string, id: int, reason: string}>}
     */
    public function erase(string $userId, string $actor, string $reason, ?string $erasureId = null): array
    {
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        $erasureId = $erasureId === null || trim($erasureId) === '' ? null : mb_substr(trim($erasureId), 0, 64);

        // First too: when it fails, nothing was erased yet and the erasure can be repeated.
        $forgotten = $this->forgetMails($userId);

        // Provider calls run outside transactions; what they leave payable is still decided under the locks below.
        if ($this->expireCheckouts !== null) {
            try {
                ($this->expireCheckouts)($userId, $actor);
            } catch (\Throwable) {
                // A checkout not expired is left for review.
            }
        }

        $result = DB::transaction(function () use ($userId, $erasureId): array {
            $now = $this->clock->now();
            $erasable = [];
            $review = [];
            $keep = [];
            // Member rows first, in the order the event handlers lock them.
            DB::table(Members::TABLE)->where('local_user_id', $userId)->orderBy('id')->lockForUpdate()->get();

            foreach (DB::table(SubscriptionStore::TABLE)->where('local_user_id', $userId)->whereNull('erased_at')->orderBy('id')->lockForUpdate()->get() as $row) {
                if (($blocker = $this->blocker($row, $now)) === null) {
                    $erasable[] = (int) $row->id;
                } else {
                    $review[] = ['location' => SubscriptionStore::TABLE, 'id' => (int) $row->id, 'reason' => $blocker];
                    $keep[(string) $row->environment] = true;
                }
            }

            DB::table(SubscriptionStore::TABLE)->whereIn('id', array_column($review, 'id'))->whereNull('erasure_requested_at')
                ->update(['erasure_requested_at' => $now, 'updated_at' => $now]);

            $count = DB::table(SubscriptionStore::TABLE)->whereIn('id', $erasable)->update(['local_user_id' => self::ERASED_USER, 'intent_key' => null,
                'deadline_at' => null, 'erasure_requested_at' => null, 'erased_at' => $now, 'erasure_id' => $erasureId, 'updated_at' => $now]);
            // The confirmation of an erased subscription is not sent any more; the record of the consent stays.
            $count += DB::table(Consents::TABLE)->whereIn('subscription_id', $erasable)->update(['local_user_id' => self::ERASED_USER,
                'announce_due_at' => null, 'announce_lease_until' => null, 'announce_error' => null, 'updated_at' => $now]);
            $count += DB::table(Mails::TABLE)->whereIn('subscription_id', $erasable)->where('status', Mails::PENDING)->delete();
            $count += DB::table(Checkouts::CALLS)->whereIn('subscription_id', $erasable)->delete();
            $count += DB::table(PayerAddresses::TABLE)->whereIn('subscription_id', $erasable)->delete();
            $count += DB::table(Mails::TABLE)->whereIn('subscription_id', $erasable)
                ->where(static fn ($q) => $q->whereNotNull('data')->orWhereNotNull('error'))->update(['data' => null, 'error' => null, 'updated_at' => $now]);

            foreach ([History::TABLE, Refunds::TABLE, Revocations::TABLE] as $table) {
                $count += DB::table($table)->whereIn('subscription_id', $erasable)->where('actor_id', 'member:' . $userId)
                    ->update(['actor_id' => self::ERASED_ACTOR]);
            }

            // A subscription left for review still needs the member's level and checkout in its environment.
            foreach ([Members::TABLE, Checkouts::TABLE] as $table) {
                $count += DB::table($table)->where('local_user_id', $userId)->whereNotIn('environment', array_keys($keep))->delete();
            }

            // The answer may not reach the operator, so the rows carry the mark themselves (ReasonReviews).
            $text = $this->staffText($erasable);

            foreach (ReasonReviews::TABLES as $table) {
                ReasonReviews::mark($table, array_column(array_filter($text, static fn (array $item): bool => $item['location'] === $table), 'id'), $now);
            }

            return ['erased' => $count, 'needs_review' => [...$review, ...$text]];
        }, 3);

        // Again for a mail that was going out meanwhile: the transaction waited for it.
        $forgotten += $this->forgetMails($userId);

        return ['erased' => $result['erased'] + $forgotten] + $result;
    }

    /** Removes the user's address from aFina's records of sent mails. @return int records changed */
    public function forgetMails(string $userId): int
    {
        return $this->forgetMails === null ? 0 : ($this->forgetMails)($userId);
    }

    /**
     * Rows of the given subscriptions with a free-text reason; the text stays and the operator checks it for a name.
     *
     * @param list<int> $subscriptionIds
     * @return list<array{location: string, id: int, reason: string}>
     */
    private function staffText(array $subscriptionIds): array
    {
        $review = [];

        foreach (ReasonReviews::TABLES as $table) {
            foreach (DB::table($table)->whereIn('subscription_id', $subscriptionIds)->whereNotNull('reason')->where('reason', '!=', '')->orderBy('id')->pluck('id') as $id) {
                $review[] = ['location' => $table, 'id' => (int) $id, 'reason' => self::STAFF_TEXT];
            }
        }

        return $review;
    }

    /** Why a subscription cannot be erased now, or null when it can. */
    private function blocker(object $row, string $now): ?string
    {
        if ($row->status === Status::INCOMPLETE && $row->subscription_ref === null) {
            $checkout = DB::table(Checkouts::TABLE)->where('subscription_id', $row->id)->first();

            // Never linked to the provider: only a checkout still open, or a call not settled yet, could be paid.
            return Checkouts::unsettled((int) $row->id) || ($checkout !== null && Checkouts::open($checkout, $now) !== null) ? self::OPEN_CHECKOUT : null;
        }

        if ($row->status !== Status::ENDED) {
            return self::NOT_ENDED;
        }

        // Ended here by the renewal wait or a refund while the provider may still bill: the provider must cancel first.
        if ($row->provider_status !== null && $row->provider_status !== 'canceled') {
            return self::PROVIDER_BILLING;
        }

        $refunds = DB::table(Refunds::TABLE)->where('subscription_id', $row->id)->where(static fn ($q) => $q
            ->whereIn('status', self::REFUND_OPEN_STATUSES)->orWhereIn('provider_cancel', [...Refunds::CANCEL_OPEN, ...Refunds::CANCEL_FAILED]));

        if ($refunds->exists()) {
            return self::REFUND_OPEN;
        }

        return DB::table(Revocations::TABLE)->where('subscription_id', $row->id)->where('status', Revocations::AWAITING)->exists()
            ? self::CREDIT_DECISION : null;
    }

    /** @return array<string, list<object>> the subject's rows per table */
    private function rows(string $userId): array
    {
        $subscriptions = DB::table(SubscriptionStore::TABLE)->where('local_user_id', $userId)->whereNull('erased_at')->orderBy('id')->get()->all();
        $ids = array_map(static fn (object $row): int => (int) $row->id, $subscriptions);
        $rows = [SubscriptionStore::TABLE => $subscriptions];

        foreach ([Members::TABLE, Checkouts::TABLE] as $table) {
            $rows[$table] = DB::table($table)->where('local_user_id', $userId)->orderBy('id')->get()->all();
        }

        $rows[Consents::TABLE] = DB::table(Consents::TABLE)->whereIn('subscription_id', $ids)->orderBy('id')->get()->all();

        foreach (self::LINKED as $table) {
            $rows[$table] = DB::table($table)->whereIn('subscription_id', $ids)->orderBy('id')->get()->all();
        }

        $linked = array_filter($subscriptions, static fn (object $row): bool => $row->subscription_ref !== null);
        $rows[self::FAILURES] = $linked === [] ? [] : DB::table(self::FAILURES)->where(static function ($q) use ($linked): void {
            foreach ($linked as $row) {
                $q->orWhere(static fn ($c) => $c->where('connection_id', $row->connection_id)->where('subscription_ref', $row->subscription_ref));
            }
        })->orderBy('id')->get()->all();

        return $rows;
    }
}

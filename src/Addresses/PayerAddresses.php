<?php

namespace Elcreator\aFinaSubscriptions\Addresses;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\Checkouts;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Time;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The payer's address given when a subscription was opened (afsub_addresses), for the orders of its periods. What is
 * complete and whether it is required is aFina's decision (Addresses\AddressCheck, AddressRule); with an aFina that has
 * neither, nothing is asked for, stored or written. Personal data: values never go to history, logs, events or reads.
 *
 * An address is an array with the keys of an sCommerce order's `user_info.address`: country (its code), state, city,
 * street, zip.
 */
final class PayerAddresses
{
    public const TABLE = 'afsub_addresses';

    /** Days an address is kept after its checkout or subscription is known to be over: longer than a late notification takes. */
    public const KEEP_DAYS = 30;

    /** Days without news after which it goes although a payment may still come: a yearly renewal and its retries fit in. */
    public const MAX_DAYS = 400;

    /** The newest subscriptions health() looks at. */
    private const SAMPLE = 20;

    private const MAX_LENGTH = 255;

    /** @param \Closure(): AddressRule $rule */
    public function __construct(private \Closure $rule)
    {
    }

    /** Whether this aFina knows complete addresses. */
    public static function supported(): bool
    {
        return class_exists(AddressCheck::class) && class_exists(AddressRule::class) && class_exists(Countries::class);
    }

    /** Whether no subscription may be opened without a complete address. */
    public function required(): bool
    {
        return self::supported() && ($this->rule)()->enforced();
    }

    /** @return list<string> fields of aFina's AddressCheck the address lacks */
    public static function missing(?PostalAddress $address): array
    {
        return self::supported() ? self::lacks(self::fromPostal($address)) : [];
    }

    /**
     * The address an order stores, or null when it is not complete.
     *
     * @param mixed $stored `user_info.address` of an order
     * @return array<string, string>|null
     */
    public static function completeOf(mixed $stored): ?array
    {
        if (!self::supported() || !is_array($stored)) {
            return null;
        }

        $address = self::clean(['country' => $stored['country'] ?? null, 'state' => $stored['state'] ?? $stored['region'] ?? null,
            'city' => $stored['city'] ?? null, 'street' => $stored['street'] ?? null, 'zip' => $stored['zip'] ?? $stored['postcode'] ?? null]);

        if (self::lacks($address) !== []) {
            return null;
        }

        return ['country' => Countries::fromProfile($address['country'])] + $address;
    }

    /**
     * Stores the address of a checkout, inside its transaction. A later form of the same checkout replaces it, except a
     * complete address with one that lacks something.
     *
     * @return bool false when the address kept before stays, so nothing else is to be taken from the one given
     */
    public function store(int $subscriptionId, ?PostalAddress $given): bool
    {
        if (!self::supported()) {
            return true;
        }

        $address = self::fromPostal($given);
        $missing = implode(',', self::lacks($address));
        $row = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->first();

        if ($row !== null && $row->address !== null && $missing !== '' && ($address === [] || $row->missing === '')) {
            return false;
        }

        $now = Carbon::now();
        $values = ['address' => $address === [] ? null : json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'missing' => $missing, 'updated_at' => $now];

        if ($row === null) {
            DB::table(self::TABLE)->insert($values + ['subscription_id' => $subscriptionId, 'created_at' => $now]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update($values);
        }

        return true;
    }

    /** @return array<string, string>|null the address given at the opening, complete or not */
    public function given(int $subscriptionId): ?array
    {
        $address = self::supported() ? json_decode((string) DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->value('address'), true) : null;

        return is_array($address) && $address !== [] ? $address : null;
    }

    /**
     * Deletes addresses no order can need any more. KEEP_DAYS after the last form and the expiry of a checkout whose
     * provider calls are all settled, or after the last news of a subscription that ended, is canceled at the provider
     * and has no failed invoice left. Where a payment may still come (a call not settled, a subscription the provider
     * did not cancel or canceled with an invoice unpaid), MAX_DAYS, so no address is kept for ever.
     */
    public function purge(string $now, int $limit = 100): int
    {
        $count = 0;

        foreach (self::due($now)->orderBy('a.id')->limit($limit)->get(['a.id', 'a.subscription_id']) as $row) {
            // A form or a payment may have come since the list was read. The subscription first, as its other writers do.
            $count += DB::transaction(static function () use ($row, $now): int {
                DB::table(SubscriptionStore::TABLE)->where('id', $row->subscription_id)->lockForUpdate()->first(['id']);
                DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first(['id']);

                return self::due($now)->where('a.id', $row->id)->exists()
                    ? DB::table(self::TABLE)->where('id', $row->id)->update(['address' => null]) : 0;
            }, 3);
        }

        return $count;
    }

    /** The addresses purge() may delete at $now. */
    private static function due(string $now): Builder
    {
        $before = Time::addDays($now, -self::KEEP_DAYS);
        $oldest = Time::addDays($now, -self::MAX_DAYS);
        // The provider may end the subscription long after access ended here: ended_at alone is too early.
        $quiet = static function ($q, string $since): void {
            foreach (['s.ended_at', 's.observed_at', 's.last_paid_at'] as $column) {
                $q->where(static fn ($c) => $c->whereNull($column)->orWhere($column, '<', $since));
            }
        };

        return DB::table(self::TABLE . ' as a')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'a.subscription_id')->whereNotNull('a.address')
            ->where('a.updated_at', '<', Carbon::parse($before))
            ->where(static function ($q) use ($before, $oldest, $quiet) {
                $q->where(static function ($over) use ($before, $quiet) {
                    $over->where('s.status', Status::ENDED)->where('s.provider_status', SubscriptionContract::CANCELED)->whereNull('s.failing_since')
                        // Past due without a reported failure, and not paid since.
                        ->where(static fn ($p) => $p->whereNull('s.past_due_since')->orWhereColumn('s.last_paid_at', '>=', 's.past_due_since'));
                    $quiet($over, $before);
                })->orWhere(static function ($unsure) use ($oldest, $quiet) {
                    $unsure->whereNotNull('s.subscription_ref')->whereIn('s.status', [Status::ENDED, Status::INCOMPLETE])
                        ->where('a.updated_at', '<', Carbon::parse($oldest));
                    $quiet($unsure, $oldest);
                })->orWhere(static function ($unlinked) use ($before, $oldest) {
                    $unlinked->whereNull('s.subscription_ref')->where('s.paid_periods', 0)
                        ->whereNotExists(static fn ($c) => $c->from(Checkouts::TABLE . ' as c')->whereColumn('c.subscription_id', 's.id')->where('c.expires_at', '>=', $before))
                        ->where(static fn ($c) => $c->where('a.updated_at', '<', Carbon::parse($oldest))
                            ->orWhereNotExists(static fn ($u) => $u->from(Checkouts::CALLS . ' as u')->whereColumn('u.subscription_id', 's.id')));
                });
            });
    }

    /**
     * Whether the address is required, and what the newest subscriptions were opened without, so the owner sees whether
     * the subscribe page sends it before switching the rule on. Null with an aFina without the rule.
     *
     * @return array{required: bool, newest: int, incomplete: int, missing: array<string, int>}|null
     */
    public function health(?string $environment = null): ?array
    {
        if (!self::supported()) {
            return null;
        }

        // No row: opened before this package asked for an address.
        $rows = DB::table(SubscriptionStore::TABLE . ' as s')->leftJoin(self::TABLE . ' as a', 'a.subscription_id', '=', 's.id')->whereNull('s.erased_at')
            ->when($environment !== null, static fn ($q) => $q->where('s.environment', $environment))
            ->orderByDesc('s.id')->limit(self::SAMPLE)->get(['a.missing'])
            ->map(static fn (object $row): array => $row->missing === null ? self::lacks([]) : array_values(array_filter(explode(',', (string) $row->missing))));
        $counts = array_count_values(array_merge(...$rows->all()));

        return ['required' => $this->required(), 'newest' => $rows->count(), 'incomplete' => $rows->filter()->count(),
            'missing' => array_replace(array_intersect_key(array_flip(AddressCheck::FIELDS), $counts), $counts)];
    }

    /** The country code of an address, null when it names none for sure. */
    public static function country(?PostalAddress $address): ?string
    {
        return $address?->country ?? (class_exists(Countries::class) ? Countries::fromProfile($address?->countryText) : null);
    }

    /** @return array<string, string> */
    private static function fromPostal(?PostalAddress $address): array
    {
        if ($address === null) {
            return [];
        }

        $line1 = trim((string) $address->line1);
        $line2 = trim((string) $address->line2);

        return self::clean([
            'country' => $address->country ?? Countries::fromProfile($address->countryText) ?? $address->countryText,
            'state' => $address->region,
            'city' => $address->city,
            // An order has one street line.
            'street' => $line1 === '' || $line2 === '' ? $line1 : $line1 . ', ' . $line2,
            'zip' => $address->postcode,
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, string> the fields that have a value
     */
    private static function clean(array $fields): array
    {
        return array_filter(array_map(static fn (mixed $value): string => is_scalar($value) ? mb_substr(trim((string) $value), 0, self::MAX_LENGTH) : '', $fields),
            static fn (string $value): bool => $value !== '');
    }

    /**
     * @param array<string, string> $address
     * @return list<string>
     */
    private static function lacks(array $address): array
    {
        return AddressCheck::missing(new PostalAddress(line1: $address['street'] ?? null, city: $address['city'] ?? null, postcode: $address['zip'] ?? null,
            country: Countries::fromProfile($address['country'] ?? null)));
    }
}

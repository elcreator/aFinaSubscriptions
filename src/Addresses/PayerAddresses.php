<?php

namespace Elcreator\aFinaSubscriptions\Addresses;

use Carbon\Carbon;
use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Time;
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

    /** Days an address is kept after its checkout or subscription is over: longer than a late notification takes. */
    public const KEEP_DAYS = 30;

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
     */
    public function store(int $subscriptionId, ?PostalAddress $given): void
    {
        if (!self::supported()) {
            return;
        }

        $address = self::fromPostal($given);
        $missing = implode(',', self::lacks($address));
        $row = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->first();

        if ($row !== null && $row->address !== null && $missing !== '' && ($address === [] || $row->missing === '')) {
            return;
        }

        $now = Carbon::now();
        $values = ['address' => $address === [] ? null : json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'missing' => $missing, 'updated_at' => $now];

        if ($row === null) {
            DB::table(self::TABLE)->insert($values + ['subscription_id' => $subscriptionId, 'created_at' => $now]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update($values);
        }
    }

    /** @return array<string, string>|null the address given at the opening, complete or not */
    public function given(int $subscriptionId): ?array
    {
        $address = self::supported() ? json_decode((string) DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->value('address'), true) : null;

        return is_array($address) && $address !== [] ? $address : null;
    }

    /**
     * Deletes addresses no order can need any more, KEEP_DAYS after the checkout was last opened without a subscription
     * following, or after the subscription ended. One the provider still bills keeps its address.
     */
    public function purge(string $now, int $limit = 100): int
    {
        $before = Time::addDays($now, -self::KEEP_DAYS);
        $ids = DB::table(self::TABLE . ' as a')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'a.subscription_id')->whereNotNull('a.address')
            ->where(static function ($q) use ($before) {
                $q->where(static fn ($e) => $e->where('s.status', Status::ENDED)->whereNotNull('s.ended_at')->where('s.ended_at', '<', $before)
                    ->where(static fn ($p) => $p->whereNull('s.provider_status')->orWhere('s.provider_status', 'canceled')))
                    ->orWhere(static fn ($n) => $n->whereNull('s.subscription_ref')->where('s.paid_periods', 0)
                        ->where('a.updated_at', '<', Carbon::parse($before)));
            })->orderBy('a.id')->limit($limit)->pluck('a.id');

        return $ids->isEmpty() ? 0 : DB::table(self::TABLE)->whereIn('id', $ids->all())->update(['address' => null]);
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

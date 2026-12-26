<?php

use EvolutionCMS\Support\SiteTimezone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TZ04: what the end of the withdrawal period is counted with, kept with the consent. `day_zone` is the IANA zone its
 * days are taken in and `day_zone_from` how it is known (recorded, or assumed for rows older than this);
 * `buyer_country` is ISO 3166-1 alpha-2; `withdrawal_ends_ts` is the latest end shown so far, seconds since 1970 UTC.
 * Safe to run again after a run that stopped.
 */
return new class extends Migration
{
    private const TABLE = 'afsub_consents';

    public function up(): void
    {
        foreach (['day_zone' => 64, 'day_zone_from' => 8, 'buyer_country' => 2] as $column => $length) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $table->string($column, $length)->nullable());
            }
        }

        if (!Schema::hasColumn(self::TABLE, 'withdrawal_ends_ts')) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->bigInteger('withdrawal_ends_ts')->nullable());
        }

        DB::table(self::TABLE)->whereNull('day_zone')->update([
            'day_zone' => SiteTimezone::resolve(function_exists('evo') ? evo()->getConfig('site_timezone') : null),
            'day_zone_from' => 'assumed',
        ]);

        if (!Schema::hasTable('afsub_addresses')) {
            return;
        }

        DB::table('afsub_addresses')->whereNotNull('address')->orderBy('id')->chunkById(200, static function ($rows): void {
            foreach ($rows as $row) {
                $address = json_decode((string) $row->address, true);
                $country = is_array($address) ? ($address['country'] ?? null) : null;

                if (is_string($country) && preg_match('/^[A-Z]{2}$/D', $country) === 1) {
                    DB::table(self::TABLE)->where('subscription_id', $row->subscription_id)->whereNull('buyer_country')->update(['buyer_country' => $country]);
                }
            }
        });
    }

    public function down(): void
    {
        foreach (['day_zone', 'day_zone_from', 'buyer_country', 'withdrawal_ends_ts'] as $column) {
            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};

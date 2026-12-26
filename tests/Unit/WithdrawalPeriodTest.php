<?php

/** The end of the withdrawal period: LB-EU-REG-1182-3, LB-EU-REG-1182-3-4, LB-SK-HOLIDAYS, LB-CZ-HOLIDAYS. */

use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Withdrawal\Holidays;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalReview;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function afsubPeriodBoot(string $zone, ?string $seller = 'SK', array $holidays = []): void
{
    test()->app = afsubBoot(['withdrawal' => ['period_days' => 14, 'text_version' => '2026-12', 'seller_country' => $seller, 'holidays' => $holidays]]);
    AfsubTestCore::$config['site_timezone'] = $zone;
}

/** The end of the window of a contract concluded at $concluded by a buyer of $buyer. */
function afsubEnd(string $concluded, ?string $buyer = 'SK'): string
{
    $uuid = afsubActive();
    DB::table('afsub_consents')->update(['buyer_country' => $buyer]);
    DB::table('afsub_periods')->update(['period_start' => $concluded]);

    return test()->app->make(WithdrawalWindow::class)->state($uuid)['closes_at'];
}

function afsubReview(): WithdrawalReview
{
    return test()->app->make(WithdrawalReview::class);
}

/** As a consent recorded before the time zone was kept. */
function afsubOldConsent(): void
{
    DB::table('afsub_consents')->update(['day_zone_from' => 'assumed', 'withdrawal_ends_ts' => null]);
}

it('ends with the last hour of the last day in the kept zone', function (string $zone, string $concluded, string $ends) {
    afsubPeriodBoot($zone, null);

    expect(afsubEnd($concluded, null))->toBe($ends);
})->with([
    'Bratislava, 1 January 00:30, last day Friday' => ['Europe/Bratislava', '2026-12-31T23:30:00.000Z', '2027-01-15T23:00:00.000Z'],
    'New York, still 31 December, last day Thursday' => ['America/New_York', '2027-01-01T04:30:00.000Z', '2027-01-15T05:00:00.000Z'],
    'Auckland, 1 January 00:30' => ['Pacific/Auckland', '2026-12-31T11:30:00.000Z', '2027-01-15T11:00:00.000Z'],
    'first pass of the repeated autumn hour' => ['Europe/Bratislava', '2027-10-31T00:30:00.000Z', '2027-11-15T23:00:00.000Z'],
    'second pass of the repeated autumn hour' => ['Europe/Bratislava', '2027-10-31T01:30:00.000Z', '2027-11-15T23:00:00.000Z'],
    'the clocks go forward in the period' => ['Europe/Bratislava', '2027-03-18T10:00:00.000Z', '2027-04-01T22:00:00.000Z'],
    'Saturday moves to Monday' => ['Europe/Bratislava', '2027-01-02T10:00:00.000Z', '2027-01-18T23:00:00.000Z'],
    'Sunday moves to Monday' => ['Europe/Bratislava', '2027-01-03T10:00:00.000Z', '2027-01-18T23:00:00.000Z'],
]);

it('moves on to a day that is a working day for the seller and the buyer', function (?string $seller, ?string $buyer, string $concluded, string $ends) {
    afsubPeriodBoot('Europe/Bratislava', $seller);

    expect(afsubEnd($concluded, $buyer))->toBe($ends);
})->with([
    'Christmas into a weekend' => ['SK', 'SK', '2026-12-10T10:00:00.000Z', '2026-12-28T23:00:00.000Z'],
    'Epiphany, seller only' => ['SK', 'CZ', '2026-12-23T10:00:00.000Z', '2027-01-07T23:00:00.000Z'],
    'Epiphany, buyer only' => ['CZ', 'SK', '2026-12-23T10:00:00.000Z', '2027-01-07T23:00:00.000Z'],
    'Epiphany, neither' => ['CZ', 'CZ', '2026-12-23T10:00:00.000Z', '2027-01-06T23:00:00.000Z'],
    // 5 July 2027 is a Monday in both, 6 July is Czech only.
    'both lists in a row' => ['SK', 'CZ', '2027-06-21T10:00:00.000Z', '2027-07-07T22:00:00.000Z'],
    'buyer unknown keeps the seller list' => ['SK', null, '2026-12-23T10:00:00.000Z', '2027-01-07T23:00:00.000Z'],
    'buyer country without a list keeps the seller list' => ['SK', 'DE', '2026-12-23T10:00:00.000Z', '2027-01-07T23:00:00.000Z'],
    'Good Friday to Easter Monday' => ['CZ', 'CZ', '2027-03-12T10:00:00.000Z', '2027-03-30T22:00:00.000Z'],
]);

it('assumes no seller country and takes the holidays of any country from the config', function () {
    $default = (require dirname(__DIR__, 2) . '/config/aFinaSubscriptions.php')['withdrawal'];
    afsubPeriodBoot('Europe/Vienna', 'AT', ['AT' => ['01-06', 'easter+39', '10-26']]);
    // 26 October 2027, a Tuesday, is the last of the 14 days.
    $ends = afsubEnd('2027-10-12T10:00:00.000Z', 'AT');

    expect([$default['seller_country'], $default['holidays']])->toBe([null, []])
        ->and($ends)->toBe('2027-10-27T22:00:00.000Z')
        ->and(afsubReview()->holidays()['missing_lists'])->toBe([])
        ->and((new Holidays('PL', ['AT' => ['10-26']]))->countries())->toBe(['PL', 'AT', 'SK', 'CZ']);
});

it('counts disputed Slovak days and marks them unverified', function () {
    $days = new Holidays('SK');

    expect(array_keys(array_filter($days->of('SK', 2026))))->toBe(['2026-05-08', '2026-09-01', '2026-09-15', '2026-10-28', '2026-11-17'])
        ->and(array_keys(array_filter($days->of('SK', 2027))))->toBe(['2027-09-01', '2027-10-28', '2027-11-17'])
        ->and($days->of('SK', 2027))->toHaveCount(16)
        // The Czech list as published in the Official Journal for 2026, C/2025/6771.
        ->and(array_keys($days->of('CZ', 2026)))->toBe(['2026-01-01', '2026-04-03', '2026-04-06', '2026-05-01', '2026-05-08', '2026-07-05', '2026-07-06',
            '2026-09-28', '2026-10-28', '2026-11-17', '2026-12-24', '2026-12-25', '2026-12-26'])
        ->and(array_filter($days->of('CZ', 2026)))->toBe([]);
});

it('adds the holidays of the config and reports entries it cannot read', function () {
    $days = new Holidays('SK', ['at' => ['01-06', 'easter+39', '2027-10-26', '13-01', 'easter', 5], 'SK' => ['2027-01-07'], 'Austria' => ['01-01']]);

    expect(array_keys($days->of('AT', 2027)))->toBe(['2027-01-06', '2027-05-06', '2027-10-26'])
        ->and($days->invalid())->toBe(['AT 13-01', 'AT easter', 'AT', 'Austria'])
        ->and($days->workingDay('2027-01-06', ['SK']))->toBe('2027-01-08')
        ->and((new Holidays(null, ['AT' => ['2027-10-26']]))->knows('AT', 2028))->toBeFalse()
        ->and($days->knows('DE', 2027))->toBeFalse();
});

it('reports a built-in list as missing after the last year it was checked for, and still counts its days', function () {
    $days = new Holidays('SK', ['SK' => ['01-07']]);
    afsubPeriodBoot('Europe/Bratislava', 'CZ');
    $now = afsubReview()->holidays()['missing_lists'];
    afsubAt('2027-12-20 10:00:00');

    expect([$days->knows('SK', 2027), $days->knows('SK', 2028)])->toBe([true, false])
        ->and($days->workingDay('2028-01-06', ['SK']))->toBe('2028-01-10')
        ->and($now)->toBe([])
        ->and(afsubReview()->holidays()['missing_lists'])->toBe(['CZ']);
});

it('keeps no end for a staff read', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    $this->app->make(Reads::class)->member($uuid);
    afsubReview()->refused();
    $staff = DB::table('afsub_consents')->value('withdrawal_ends_ts');
    $this->app->make(WithdrawalWindow::class)->state($uuid);

    expect($staff)->toBeNull()
        ->and((int) DB::table('afsub_consents')->value('withdrawal_ends_ts'))->toBe(strtotime('2026-12-21T23:00:00Z'));
});

it('returns the later end another request kept since the consent was read', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    $consents = $this->app->make(Elcreator\aFinaSubscriptions\Withdrawal\Consents::class);
    $id = (int) afsubRow($uuid)->id;
    $later = strtotime('2026-12-23T23:00:00Z');
    // Both requests read the consent before either kept an end.
    $first = $consents->keepEnd($id, null, $later);
    $second = $consents->keepEnd($id, null, strtotime('2026-12-21T23:00:00Z'));

    expect([$first, $second])->toBe([$later, $later])
        ->and((int) DB::table('afsub_consents')->value('withdrawal_ends_ts'))->toBe($later);
});

it('returns the later end another request kept although the end read before was enough', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    $consents = $this->app->make(Elcreator\aFinaSubscriptions\Withdrawal\Consents::class);
    $id = (int) afsubRow($uuid)->id;
    $read = strtotime('2026-12-21T23:00:00Z');
    $later = strtotime('2026-12-23T23:00:00Z');
    $consents->keepEnd($id, null, $read);
    // A worker with another holiday list extends it after this request read the consent.
    $consents->keepEnd($id, $read, $later);

    expect($consents->keepEnd($id, $read, $read))->toBe($later)
        ->and((int) DB::table('afsub_consents')->value('withdrawal_ends_ts'))->toBe($later);
});

it('counts in the zone kept with the consent after the site moved', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    AfsubTestCore::$config['site_timezone'] = 'America/New_York';

    expect($this->app->make(WithdrawalWindow::class)->state($uuid))->toMatchArray(['closes_at' => '2026-12-21T23:00:00.000Z', 'zone' => 'Europe/Bratislava'])
        ->and((array) DB::table('afsub_consents')->first())->toMatchArray(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'recorded', 'buyer_country' => 'SK']);
});

it('never shortens an end that was shown', function () {
    afsubPeriodBoot('Europe/Bratislava', 'SK', ['SK' => ['2026-12-21']]);
    $uuid = afsubActive();
    $shown = $this->app->make(WithdrawalWindow::class)->state($uuid)['closes_at'];
    $row = DB::table('afsub_consents')->first();
    $store = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore::class);
    $consents = $this->app->make(Elcreator\aFinaSubscriptions\Withdrawal\Consents::class);
    $clock = $this->app->make(Elcreator\aFinaSubscriptions\Support\Clock::class);
    $without = new WithdrawalWindow($consents, $store, $clock, new Holidays());
    DB::table('afsub_consents')->update(['day_zone' => 'Pacific/Auckland']);
    $later = new WithdrawalWindow($consents, $store, $clock, new Holidays('SK', ['SK' => ['2026-12-21', '2026-12-22', '2026-12-23']]));

    expect($shown)->toBe('2026-12-22T23:00:00.000Z')
        ->and((int) $row->withdrawal_ends_ts)->toBe(strtotime($shown))
        ->and($without->state($uuid)['closes_at'])->toBe($shown)
        // 24 to 27 December follow: the next working day is Monday 28 December.
        ->and($later->state($uuid)['closes_at'])->toBe('2026-12-28T11:00:00.000Z');
});

it('keeps the end an older consent was shown when the clocks went forward', function () {
    afsubPeriodBoot('Europe/Bratislava', null);
    // Thursday 23:30; 14 x 24 hours later it is 00:30 of the day after the last day.
    $uuid = afsubActive();
    DB::table('afsub_periods')->update(['period_start' => '2027-03-18T22:30:00.000Z']);
    $window = $this->app->make(WithdrawalWindow::class);
    $new = $window->state($uuid)['closes_at'];
    afsubOldConsent();

    expect($new)->toBe('2027-04-01T22:00:00.000Z')
        ->and($window->state($uuid)['closes_at'])->toBe('2027-04-01T22:30:00.000Z');
});

it('charges for the real time used also on a day the period was extended to', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $due = $this->app->make(WithdrawalWindow::class)->proRata(afsubActive(), '2026-12-21T09:59:00.000Z');

    expect($due)->toMatchArray(['used_seconds' => 15 * 86400, 'total_seconds' => 31 * 86400, 'charge_minor' => 334, 'refund_minor' => 356]);
});

it('takes a period of no days as over at once', function () {
    $this->app = afsubBoot(['withdrawal' => ['period_days' => 0, 'text_version' => '2026-12']]);

    expect($this->app->make(WithdrawalWindow::class)->state(afsubActive()))->toMatchArray(['closes_at' => AFSUB_PERIOD_START, 'open' => false]);
});

it('takes the buyer country of a later form of the same checkout', function () {
    afsubPeriodBoot('Europe/Bratislava');
    afsubCheckout();
    $again = fn ($address) => afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/thanks',
        'https://site.example.test/plans', 'form-2', $address);
    $again(afsubAddress(['country' => 'CZ', 'countryText' => null]));

    expect(DB::table('afsub_consents')->pluck('buyer_country')->all())->toBe(['CZ']);
});

it('keeps the buyer country of the address it keeps', function (string $intent) {
    afsubPeriodBoot('Europe/Bratislava');
    // An incomplete address reaches a checkout only while aFina's address rule is off.
    DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
    $uuid = afsubCheckout();
    afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/thanks', 'https://site.example.test/plans',
        $intent, new Elcreator\aFina\Commerce\PostalAddress(city: 'Brno', country: 'CZ'));

    expect(DB::table('afsub_consents')->pluck('buyer_country')->all())->toBe(['SK'])
        ->and($this->app->make(PayerAddresses::class)->given((int) afsubRow($uuid)->id)['country'])->toBe('SK');
})->with(['the same form again' => 'form-1', 'another form' => 'form-2'])
    ->skip(fn () => !PayerAddresses::supported(), 'needs an aFina with the address rule');

it('knows no buyer country when the address put in place names none', function (string $intent) {
    afsubPeriodBoot('Europe/Bratislava');
    DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
    $form = static fn (string $id, ?Elcreator\aFina\Commerce\PostalAddress $address) => afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(),
        'https://site.example.test/thanks', 'https://site.example.test/plans', $id, $address);
    $form('form-1', new Elcreator\aFina\Commerce\PostalAddress(city: 'Brno', country: 'CZ'));
    $form($intent, null);
    expect(DB::table('afsub_consents')->pluck('buyer_country')->all())->toBe(['CZ']);

    $form($intent, new Elcreator\aFina\Commerce\PostalAddress(city: 'Wien'));
    expect(DB::table('afsub_consents')->pluck('buyer_country')->all())->toBe([null])
        ->and($this->app->make(PayerAddresses::class)->given((int) DB::table('afsub_consents')->value('subscription_id')))->toBe(['city' => 'Wien']);
})->with(['the same form again' => 'form-1', 'another form' => 'form-2'])
    ->skip(fn () => !PayerAddresses::supported(), 'needs an aFina with the address rule');

it('names what is missing to extend the periods', function () {
    afsubPeriodBoot('Europe/Bratislava', null, ['Austria' => []]);
    afsubActive();
    $gaps = fn () => $this->app->make(Reads::class)->health()['withdrawal_holidays'];
    $known = $gaps();
    DB::table('afsub_consents')->update(['buyer_country' => 'DE']);
    $listless = $gaps();
    DB::table('afsub_consents')->update(['buyer_country' => null]);
    $unknown = $gaps();
    $live = afsubReview()->holidays('live');
    afsubAt('2027-03-01 10:00:00');

    expect($known)->toBe(['seller_country' => null, 'missing_lists' => [], 'unknown_buyers' => 0, 'invalid' => ['Austria']])
        ->and($listless['missing_lists'])->toBe(['DE'])
        ->and($unknown['unknown_buyers'])->toBe(1)
        ->and($live['unknown_buyers'])->toBe(0)
        ->and($gaps()['unknown_buyers'])->toBe(0);

    $this->app = afsubBoot(['withdrawal' => ['subscription_mode' => 'content', 'text_version' => '2026-12']]);
    expect(afsubReview()->holidays())->toBeNull();
});

it('keeps warning about a period recorded longer than the one configured now', function () {
    afsubPeriodBoot('Europe/Bratislava');
    afsubActive();
    DB::table('afsub_consents')->update(['period_days' => 60, 'buyer_country' => 'DE']);
    // Accepted on 6 December 2026: 50 days later the 60 days still run, although 14 are configured.
    afsubAt('2027-01-25 10:00:00');
    $open = afsubReview()->holidays()['missing_lists'];
    afsubAt('2027-04-01 10:00:00');

    expect($open)->toBe(['DE'])
        ->and(afsubReview()->holidays()['missing_lists'])->toBe([]);
});

it('warns about a period still open because the payment came long after the consent', function (?string $start) {
    afsubPeriodBoot('Europe/Bratislava');
    afsubActive();
    // Accepted on 6 December 2026, paid 86 days later.
    DB::table('afsub_periods')->update(['period_start' => $start, 'paid_at' => '2027-03-02T10:00:00.000Z']);
    DB::table('afsub_consents')->update(['buyer_country' => 'DE']);
    afsubAt('2027-03-05 10:00:00');
    $listless = afsubReview()->holidays();
    DB::table('afsub_consents')->update(['buyer_country' => null]);
    $unknown = afsubReview()->holidays();
    afsubAt('2027-06-01 10:00:00');

    expect($listless['missing_lists'])->toBe(['DE'])
        ->and($unknown['unknown_buyers'])->toBe(1)
        ->and(afsubReview()->holidays()['unknown_buyers'])->toBe(0);
})->with(['by the start of the period' => '2027-03-02T10:00:00.000Z', 'by the payment when no start is known' => null]);

it('asks for the list of the year in which a longer recorded period still ends', function () {
    afsubPeriodBoot('Europe/Bratislava', 'SK');
    afsubActive();
    DB::table('afsub_consents')->update(['period_days' => 60, 'accepted_at' => '2027-12-01T10:00:00.000Z']);
    afsubAt('2027-12-10 10:00:00');

    expect(afsubReview()->holidays()['missing_lists'])->toBe(['SK']);
});

it('lists a refusal a later holiday list would not have made, and refunds nothing', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    afsubAt('2026-12-22 10:00:00');
    $refuse = fn () => afsubRefusal(fn () => $this->app->make(Refunds::class)->requestWithdrawal($uuid, 42));
    $refusals = [$refuse(), $refuse()];
    $before = afsubReview()->refused();

    $this->app->forgetInstance(WithdrawalWindow::class);
    $this->app->forgetInstance(WithdrawalReview::class);
    $this->app->instance(Holidays::class, new Holidays('SK', ['SK' => ['2026-12-21']]));

    expect($refusals)->toBe(['withdrawal_closed', 'withdrawal_closed'])
        ->and(DB::table('afsub_history')->where('kind', 'withdrawal_late')->count())->toBe(1)
        ->and($before)->toBe([])
        ->and(afsubReview()->refused())->toHaveCount(1)
        ->and(afsubReview()->refused()[0])->toMatchArray(['subscription_id' => $uuid, 'user_id' => '42', 'why' => 'refused', 'at' => '2026-12-22T10:00:00.000Z',
            'closes_at' => '2026-12-22T23:00:00.000Z'])
        ->and(DB::table('afsub_refunds')->count())->toBe(0);
});

it('lists older subscriptions whose period ended early, those canceled in between first', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    afsubOldConsent();
    $running = afsubReview()->refused();
    afsubAt('2026-12-23 10:00:00');
    $possible = afsubReview()->refused();
    DB::table('afsub_subscriptions')->update(['canceled_at' => '2026-12-21T08:00:00.000Z']);
    $canceled = afsubReview()->refused();
    $live = afsubReview()->refused('live');
    DB::table('afsub_subscriptions')->update(['revoked_at' => '2026-12-21T09:00:00.000Z']);

    expect($running)->toBe([])
        ->and($possible)->toBe([['subscription_id' => $uuid, 'user_id' => '42', 'why' => 'possible', 'at' => null, 'counted_before' => '2026-12-20T09:59:00.000Z',
            'closes_at' => '2026-12-21T23:00:00.000Z', 'zone' => 'Europe/Bratislava']])
        ->and($canceled[0])->toMatchArray(['why' => 'canceled', 'at' => '2026-12-21T08:00:00.000Z'])
        ->and($live)->toBe([])
        ->and(afsubReview()->refused())->toBe([]);
});

it('leaves out an older subscription whose withdrawal aFina already has', function () {
    afsubPeriodBoot('Europe/Bratislava');
    $uuid = afsubActive();
    $this->app->make(Refunds::class)->requestWithdrawal($uuid, 42);
    afsubOldConsent();
    afsubAt('2026-12-23 10:00:00');

    expect(afsubReview()->refused())->toBe([]);
});

it('gives older consents the present zone as assumed and the country of the stored address, also when run again', function () {
    afsubPeriodBoot('Europe/Bratislava');
    afsubActive();
    $migration = require afsubPath('database/migrations/2026_12_26_000001_add_afsub_withdrawal_period.php');
    $migration->down();
    $dropped = Schema::hasColumn('afsub_consents', 'day_zone');
    // A run that stopped after its first column.
    Schema::table('afsub_consents', fn ($table) => $table->string('day_zone', 64)->nullable());
    $migration->up();
    $first = (array) DB::table('afsub_consents')->first();
    AfsubTestCore::$config['site_timezone'] = 'America/New_York';
    $migration->up();

    expect($dropped)->toBeFalse()
        ->and($first)->toMatchArray(['day_zone' => 'Europe/Bratislava', 'day_zone_from' => 'assumed', 'buyer_country' => 'SK', 'withdrawal_ends_ts' => null])
        ->and((array) DB::table('afsub_consents')->first())->toBe($first);
});

it('prints the missing lists, the holidays and the withdrawals to check', function () {
    afsubPeriodBoot('Europe/Bratislava', null, ['Austria' => []]);
    $uuid = afsubActive();
    afsubOldConsent();
    DB::table('afsub_consents')->update(['buyer_country' => 'DE']);
    afsubAt('2026-12-23 10:00:00');
    $command = $this->app->make(Elcreator\aFinaSubscriptions\Console\WithdrawalsCommand::class);
    $command->setLaravel($this->app);
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $exit = $command->run(new Symfony\Component\Console\Input\ArrayInput([]), $output);

    expect($exit)->toBe(0)
        ->and($output->fetch())->toContain('Seller country: NOT SET')->toContain('Countries without a holiday list: DE')->toContain('entries ignored: Austria')
        ->toContain('2026-05-08 (unverified)')->toContain('Withdrawals to check: 1')->toContain("- {$uuid} user 42: possible");
});

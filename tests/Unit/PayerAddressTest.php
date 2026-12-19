<?php

use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRequests;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrders;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Subscriptions\Checkouts;
use Elcreator\aFinaSubscriptions\Subscriptions\CommandResult;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Ticker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Models\sOrder;

/** The writer is bound directly, so these run on PHP 8.3 too: only the stubs stand in for sCommerce. */
beforeEach(function () {
    require_once dirname(__DIR__) . '/Support/SCommerceStubs.php';
    sOrder::$missing = [];
    $this->app = afsubBoot();
    $this->app->instance(PeriodOrders::class, new SCommercePeriodOrders($this->app->make(ConnectionRepository::class), $this->app->make(Settings::class)));
    afsubOrdersTable();
});

/** A site that ran before aFina had the rule and whose owner has not switched it on. */
function afsubRuleOff(): void
{
    DB::table('afina_order_address_rule')->update(['enforced_at' => null, 'enforced_by' => null]);
}

function afsubOpen(?PostalAddress $address, string $intent = 'form-1', int $user = 42): CommandResult
{
    return afsubSubscriptions()->checkout($user, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/ok', 'https://site.example.test/no', $intent, $address);
}

/** The provider links the subscription and its first invoice is paid. */
function afsubPaid(string $uuid): void
{
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();
}

function afsubNextPeriod(string $uuid, int $number): void
{
    $start = new DateTimeImmutable('2026-12-06T09:59:00.000Z');
    $at = static fn (int $months): string => $start->modify("+{$months} months")->format('Y-m-d\TH:i:s.v\Z');
    afsubWebhook('evt_in_' . $number, 'invoice.paid', afsubInvoice('in_' . $number, $uuid, ['billing_reason' => 'cycle', 'period_start' => $at($number - 1),
        'period_end' => $at($number)]));
    afsubDeliver();
}

/** @return list<array<string, mixed>|null> the stored payer's address of each order */
function afsubOrderAddresses(): array
{
    return sOrder::query()->orderBy('id')->get()->map(static fn (sOrder $order) => $order->user_info['address'] ?? null)->all();
}

function afsubWriteAddress(int $index, ?array $address): void
{
    $order = sOrder::query()->orderBy('id')->get()[$index];
    $order->user_info = ['id' => 42] + ($address === null ? [] : ['address' => $address]);
    $order->save();
}

$withoutRule = !class_exists(AddressCheck::class);

it('gives the order of every period the address from the opening, complete for aFina', function () {
    $uuid = afsubOpen(new PostalAddress(line1: ' Hlavna 1 ', line2: 'byt 4', city: 'Bratislava', postcode: '811 01', region: 'BA', countryText: 'Slovakia'))->subscriptionId;
    afsubPaid($uuid);
    afsubNextPeriod($uuid, 2);

    $address = ['country' => 'SK', 'state' => 'BA', 'city' => 'Bratislava', 'street' => 'Hlavna 1, byt 4', 'zip' => '811 01'];
    expect(afsubOrderAddresses())->toBe([$address, $address]);

    $snapshot = (new OrderMapper())->snapshot(sOrder::query()->first()->getAttributes());
    expect(AddressCheck::missing($snapshot->billingAddress))->toBe([])
        ->and($snapshot->billingAddress->toArray())->toMatchArray(['line1' => 'Hlavna 1, byt 4', 'country' => 'SK', 'postcode' => '811 01']);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('takes the address corrected in the first order for the later periods and leaves earlier orders alone', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);
    afsubWriteAddress(0, ['country' => 'Czechia', 'street' => 'Nova 2', 'city' => 'Praha', 'postcode' => '110 00', 'note' => 'x']);
    afsubNextPeriod($uuid, 2);

    expect(afsubOrderAddresses())->toBe([['country' => 'Czechia', 'street' => 'Nova 2', 'city' => 'Praha', 'postcode' => '110 00', 'note' => 'x'],
        ['country' => 'CZ', 'city' => 'Praha', 'street' => 'Nova 2', 'zip' => '110 00']]);

    // The first one still decides, whatever is written into a later order.
    afsubWriteAddress(1, ['country' => 'AT', 'street' => 'Ring 3', 'city' => 'Wien', 'zip' => '1010']);
    afsubNextPeriod($uuid, 3);
    expect(afsubOrderAddresses()[2]['city'])->toBe('Praha');
})->skip($withoutRule, 'needs an aFina with the address rule');

it('records paid periods without any address, which wait for a person, and goes on with the one written into an order', function () {
    afsubRuleOff();
    $uuid = afsubOpen(null)->subscriptionId;
    $this->app->make(AddressRule::class)->switchOn('manager:5');
    afsubPaid($uuid);
    afsubNextPeriod($uuid, 2);

    expect(afsubOrderAddresses())->toBe([null, null])
        ->and(sOrder::query()->first()->user_info)->toBe(['id' => 42])
        ->and(DB::table('afsub_periods')->pluck('status')->all())->toBe(['allocated', 'allocated'])
        ->and(afsubEvents('PaymentCaptured'))->toHaveCount(2);

    // What aFina's order source does with the stored order.
    $requests = $this->app->make(AddressRequests::class);
    $requests->seen((new OrderMapper())->snapshot(sOrder::query()->first()->getAttributes()));
    expect($requests->open()->pluck('missing')->all())->toBe(['country,street,city']);

    // A person completes the second order, not the first.
    afsubWriteAddress(1, ['country' => 'SK', 'street' => 'Hlavna 1', 'city' => 'Bratislava', 'zip' => '811 01']);
    afsubNextPeriod($uuid, 3);
    expect(afsubOrderAddresses()[2])->toBe(['country' => 'SK', 'city' => 'Bratislava', 'street' => 'Hlavna 1', 'zip' => '811 01'])
        ->and(afsubOrderAddresses()[0])->toBeNull();
})->skip($withoutRule, 'needs an aFina with the address rule');

it('opens nothing without a complete address while the rule is on, and names the missing fields', function () {
    $refused = afsubCaught(fn () => afsubOpen(new PostalAddress(line1: '-', city: 'Bratislava', country: 'SK')));

    expect($refused)->toBeInstanceOf(SubscriptionRefused::class)
        ->and($refused->refusal)->toBe('address_required')
        ->and($refused->missing)->toBe(['street', 'postcode'])
        ->and($refused->missingMessageKeys())->toBe(['street' => 'aFinaSubscriptions::global.address_missing_street',
            'postcode' => 'aFinaSubscriptions::global.address_missing_postcode'])
        ->and($refused->getMessage())->toContain('street, postcode')
        ->and(afsubCaught(fn () => afsubOpen(null))->missing)->toBe(['country', 'street', 'city'])
        ->and(DB::table('afsub_subscriptions')->count())->toBe(0)
        ->and(DB::table('afsub_checkout_calls')->count())->toBe(0)
        ->and(DB::table('afsub_addresses')->count())->toBe(0);

    foreach ([$refused->messageKey(), ...array_map(static fn ($f) => 'aFinaSubscriptions::global.address_missing_' . $f, AddressCheck::FIELDS)] as $key) {
        expect(trans($key))->not->toBe($key);
    }

    // No postal codes in Hong Kong.
    expect(afsubOpen(new PostalAddress(line1: '1 Queen Road', city: 'Central', country: 'HK'))->outcome)->toBe('pending');
})->skip($withoutRule, 'needs an aFina with the address rule');

it('opens without an address while the rule is off, and tells the owner what the newest subscriptions lack', function () {
    afsubRuleOff();
    $reads = $this->app->make(Reads::class);
    expect($reads->payerAddresses())->toBe(['required' => false, 'newest' => 0, 'incomplete' => 0, 'missing' => []]);

    afsubOpen(null);
    afsubOpen(new PostalAddress(line1: 'Hlavna 1', country: 'SK'), 'form-2', 43);
    afsubOpen(afsubAddress(), 'form-3', 44);
    // Opened before the package asked for an address.
    DB::table('afsub_addresses')->where('subscription_id', 1)->delete();

    $health = $reads->health(environment: 'test')['payer_addresses'];
    expect($health)->toBe(['required' => false, 'newest' => 3, 'incomplete' => 2, 'missing' => ['country' => 1, 'street' => 1, 'city' => 2, 'postcode' => 1]])
        ->and($reads->payerAddresses('live')['newest'])->toBe(0);

    $this->app->make(AddressRule::class)->switchOn('manager:5');
    expect($reads->payerAddresses()['required'])->toBeTrue();
})->skip($withoutRule, 'needs an aFina with the address rule');

it('keeps the address of the last form of a checkout, but never a worse one', function () {
    afsubRuleOff();
    $stored = static fn () => json_decode((string) DB::table('afsub_addresses')->value('address'), true)['city'] ?? null;
    afsubOpen(null);
    $none = $stored();
    afsubOpen(new PostalAddress(city: 'Zilina'));
    $partial = $stored();
    afsubOpen(afsubAddress(), 'form-2');
    $complete = $stored();
    afsubOpen(null);
    afsubOpen(new PostalAddress(city: 'Zilina'));
    $kept = $stored();
    afsubOpen(afsubAddress(['city' => 'Nitra']));

    expect([$none, $partial, $complete, $kept, $stored()])->toBe([null, 'Zilina', 'Bratislava', 'Bratislava', 'Nitra'])
        ->and(DB::table('afsub_addresses')->count())->toBe(1);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('exports the address to its subject and erases it with the subscription', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);
    afsubOpen(afsubAddress(['city' => 'Nitra']), 'form-2', 43);
    $this->app['config']->set(SharedSubject::SETTING, true);
    $ask = static fn (string $action): array => (new SharedSubject())->ask($action, SharedSubject::subject(null, '42', []), false,
        ['actor' => 'admin:1', 'reason' => 'Art. 17 request']);
    $exported = $ask('export')[0]['exported']['afsub_addresses'];
    // A subscription that still bills keeps it for its next order.
    $ask('erase');
    $open = DB::table('afsub_addresses')->count();
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['status' => 'ended', 'provider_status' => 'canceled']);
    $ask('erase');

    expect($exported)->toHaveCount(1)
        ->and($exported[0]['address'])->toContain('Bratislava')
        ->and($open)->toBe(2)
        ->and(DB::table('afsub_addresses')->pluck('address')->all())->toHaveCount(1)
        ->and(DB::table('afsub_addresses')->value('address'))->toContain('Nitra');
})->skip($withoutRule, 'needs an aFina with the address rule');

it('deletes the address once no order can need it, and keeps the one of a subscription that may still bill', function () {
    $paid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($paid);
    afsubOpen(afsubAddress(), 'form-2', 43);
    $ticker = $this->app->make(Ticker::class);
    $left = static fn (): array => DB::table('afsub_addresses')->whereNotNull('address')->pluck('subscription_id')->all();

    afsubAt('2027-01-06 09:59:00'); // The provider session expired on 2026-12-07.
    $early = $ticker->run()['addresses_purged'];
    afsubAt('2027-01-06 10:01:00');
    $due = $ticker->run()['addresses_purged'];

    expect([$early, $due, $left()])->toBe([0, 1, [(int) afsubRow($paid)->id]])
        // What it lacked stays known, so the warning does not count it as opened without one.
        ->and($this->app->make(Reads::class)->payerAddresses()['incomplete'])->toBe(0);

    $addresses = $this->app->make(PayerAddresses::class);
    $purge = static function (array $row, string $now) use ($addresses, $paid): int {
        DB::table('afsub_subscriptions')->where('uuid', $paid)->update($row);

        return $addresses->purge($now);
    };
    $ended = ['status' => 'ended', 'ended_at' => '2027-02-01T00:00:00.000Z'];
    expect($purge($ended + ['provider_status' => 'past_due'], '2028-02-01T00:00:00.000Z'))->toBe(0)
        ->and($purge($ended + ['provider_status' => 'canceled'], '2027-03-02T00:00:00.000Z'))->toBe(0)
        ->and($purge($ended, '2027-03-04T00:00:00.000Z'))->toBe(1)
        ->and($left())->toBe([]);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('keeps the address while the provider session is open, so a payment made late still has it on its order', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    $this->app->make(Checkouts::class)->extendTo((int) afsubRow($uuid)->id, '2027-01-20T10:00:00.000Z');
    $addresses = $this->app->make(PayerAddresses::class);

    expect($addresses->purge('2027-01-10T10:00:00.000Z'))->toBe(0)
        // A payment made just before the expiry may be reported after it.
        ->and($addresses->purge('2027-02-19T09:59:00.000Z'))->toBe(0);

    afsubPaid($uuid);
    expect(afsubOrderAddresses()[0]['city'] ?? null)->toBe('Bratislava');
})->skip($withoutRule, 'needs an aFina with the address rule');

it('deletes the address 30 days after the provider session expired', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    $this->app->make(Checkouts::class)->extendTo((int) afsubRow($uuid)->id, '2027-01-20T10:00:00.000Z');

    expect($this->app->make(PayerAddresses::class)->purge('2027-02-19T10:01:00.000Z'))->toBe(1);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('keeps the address of a checkout call that is not settled, at most 400 days', function () {
    $this->app->instance(RecurringPayments::class, new class {
        public function checkout(): never
        {
            throw new RuntimeException('Connection reset.');
        }
    });
    afsubCaught(fn () => afsubOpen(afsubAddress()));
    $addresses = $this->app->make(PayerAddresses::class);

    expect($addresses->purge('2027-03-01T00:00:00.000Z'))->toBe(0)
        ->and($addresses->purge('2028-01-10T09:59:00.000Z'))->toBe(0)
        ->and($addresses->purge('2028-01-10T10:01:00.000Z'))->toBe(1);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('keeps the address of an ended subscription while a last payment may come', function (array $row, string $kept, string $deleted) {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update($row + ['status' => 'ended', 'provider_status' => 'canceled', 'ended_at' => '2027-02-01T00:00:00.000Z']);
    $addresses = $this->app->make(PayerAddresses::class);

    expect([$addresses->purge($kept), $addresses->purge($deleted)])->toBe([0, 1]);
})->with([
    'the provider canceled it long after access ended here' => [['observed_at' => '2027-05-01T00:00:00.000Z'], '2027-05-30T00:00:00.000Z', '2027-06-01T00:00:00.000Z'],
    'it was paid once more after it ended' => [['last_paid_at' => '2027-05-01T00:00:00.000Z'], '2027-05-30T00:00:00.000Z', '2027-06-01T00:00:00.000Z'],
    'it was canceled with a failed invoice' => [['failing_since' => '2027-01-25T00:00:00.000Z'], '2028-03-06T00:00:00.000Z', '2028-03-09T00:00:00.000Z'],
    'it was canceled past due' => [['past_due_since' => '2027-01-25T00:00:00.000Z'], '2028-03-06T00:00:00.000Z', '2028-03-09T00:00:00.000Z'],
    'it was past due, then paid, then canceled' => [['past_due_since' => '2027-01-25T00:00:00.000Z', 'last_paid_at' => '2027-01-26T00:00:00.000Z'], '2027-03-02T00:00:00.000Z', '2027-03-04T00:00:00.000Z'],
    'the provider still bills it' => [['provider_status' => 'active'], '2028-03-06T00:00:00.000Z', '2028-03-09T00:00:00.000Z'],
    'the provider has not told its state' => [['provider_status' => null, 'observed_at' => null], '2028-03-06T00:00:00.000Z', '2028-03-09T00:00:00.000Z'],
    'its first payment never came' => [['status' => 'incomplete', 'provider_status' => 'incomplete', 'ended_at' => null], '2028-01-09T00:00:00.000Z', '2028-01-11T00:00:00.000Z'],
])->skip($withoutRule, 'needs an aFina with the address rule');

it('keeps an address that a form or a payment needs again after the purge listed it', function (string $table, array $change) {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['status' => 'ended', 'provider_status' => 'canceled', 'ended_at' => '2027-02-01T00:00:00.000Z']);
    $listed = false;
    DB::connection()->setEventDispatcher(new Dispatcher());
    DB::connection()->listen(static function (QueryExecuted $query) use (&$listed, $table, $change): void {
        if (!$listed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'afsub_addresses')) {
            $listed = true;
            DB::table($table)->update($change);
        }
    });
    $purged = $this->app->make(PayerAddresses::class)->purge('2027-03-04T00:00:00.000Z');

    expect($listed)->toBeTrue()
        ->and($purged)->toBe(0)
        ->and(DB::table('afsub_addresses')->value('address'))->toContain($change['address'] ?? 'Bratislava');
})->with([
    'a new address' => ['afsub_addresses', ['address' => '{"city":"Nitra"}', 'updated_at' => '2027-03-03 23:59:59']],
    'a late payment' => ['afsub_subscriptions', ['last_paid_at' => '2027-03-03T23:59:59.000Z']],
])->skip($withoutRule, 'needs an aFina with the address rule');

it('never deletes the address of a subscription that gives access', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);

    expect($this->app->make(PayerAddresses::class)->purge('2030-01-01T00:00:00.000Z'))->toBe(0);
})->skip($withoutRule, 'needs an aFina with the address rule');

it('shows the address in no read, history entry or event', function () {
    $uuid = afsubOpen(afsubAddress())->subscriptionId;
    afsubPaid($uuid);
    $reads = $this->app->make(Reads::class);
    $seen = json_encode([$reads->health(), $reads->member($uuid), $reads->subscribers(), DB::table('afsub_history')->get(), DB::table('afina_events')->get(),
        DB::table('afina_operations')->get(), afsubSubscriptions()->forUser('test', 42)], JSON_THROW_ON_ERROR);

    expect($seen)->toContain($uuid)->not->toContain('Hlavna')->not->toContain('Bratislava')->not->toContain('811 01');
})->skip($withoutRule, 'needs an aFina with the address rule');

it('works as before with an aFina without the address rule', function () {
    $uuid = afsubOpen(null)->subscriptionId;
    afsubOpen(afsubAddress(), 'form-2');
    afsubPaid($uuid);

    expect(sOrder::query()->sole()->user_info)->toBe(['id' => 42])
        ->and(DB::table('afsub_addresses')->count())->toBe(0)
        ->and($this->app->make(Reads::class)->health()['payer_addresses'])->toBeNull();
})->skip(!$withoutRule, 'needs an aFina without the address rule');

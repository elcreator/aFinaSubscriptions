<?php

use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

it('stores the withdrawal waiver with the checkout and links it to the order of the first period', function () {
    $uuid = afsubActive();
    $row = afsubRow($uuid);
    $consent = DB::table('afsub_consents')->where('subscription_id', $row->id)->first();
    $period = DB::table('afsub_periods')->first();

    expect($consent)->toMatchObject(['environment' => 'test', 'local_user_id' => '42', 'plan_code' => 'silver-monthly', 'text_version' => '2026-12',
        'period_days' => 14, 'accepted_at' => '2026-12-06T09:58:00.000Z', 'order_source' => 'subscriptions', 'order_id' => $period->uuid]);
});

it('refuses a checkout without the waiver, with an old text, or with a consent time that is not plausible', function () {
    $checkout = fn ($consent) => afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', $consent, 'https://site.example.test/ok',
        'https://site.example.test/no', 'form-1', afsubAddress());

    expect(afsubRefusal(fn () => $checkout(afsubConsent(false))))->toBe('withdrawal_consent_required')
        ->and(afsubRefusal(fn () => $checkout(afsubConsent(true, '2026-11'))))->toBe('withdrawal_text_outdated')
        ->and(afsubRefusal(fn () => $checkout(afsubConsent(true, '2026-12', '2026-12-06T10:10:00.000Z'))))->toBe('invalid_consent_time')
        ->and(afsubRefusal(fn () => $checkout(afsubConsent(true, '2026-12', '2026-12-04T10:00:00.000Z'))))->toBe('invalid_consent_time')
        ->and(afsubRefusal(fn () => $checkout(afsubConsent(true, '2026-12', '2026-12-06 09:58:00'))))->toBe('invalid_consent_time')
        ->and(DB::table('afsub_subscriptions')->count())->toBe(0)
        ->and(afsubMock()->subscriptionCalls)->toBe([]);
});

it('takes the withdrawal period and text version from config', function () {
    $this->app = afsubBoot(['withdrawal' => ['period_days' => 30, 'text_version' => 'v7']]);
    afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(true, 'v7'), 'https://site.example.test/ok', 'https://site.example.test/no', 'f', afsubAddress());

    expect(DB::table('afsub_consents')->value('period_days'))->toBe(30);
});

it('returns the same checkout for the same form intent and refuses another plan on it', function () {
    $first = afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/ok', 'https://site.example.test/no', 'form-1', afsubAddress());
    $again = afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/ok', 'https://site.example.test/no', 'form-1', afsubAddress());

    expect($first->subscriptionId)->toBe($again->subscriptionId)
        ->and($first->redirectUrl)->toBe($again->redirectUrl)
        ->and($first->redirectUrl)->toStartWith('https://mock.invalid/checkout/')
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout'])
        ->and(DB::table('afsub_subscriptions')->count())->toBe(1)
        ->and(afsubRefusal(fn () => afsubCheckout('gold-monthly')))->toBe('intent_conflict');
});

it('refuses a second subscription while one gives access, but not in the other environment', function () {
    afsubActive();

    expect(afsubRefusal(fn () => afsubCheckout('gold-monthly', 42, 'form-2')))->toBe('already_subscribed')
        ->and(afsubCheckout('gold-monthly', 42, 'form-2', 'live'))->toBeString()
        ->and(afsubCheckout('gold-monthly', 43, 'form-2'))->toBeString();
});

it('refuses unknown plans, users and environments, a missing connection and a plan without a provider price', function () {
    $this->app = afsubBoot(['connections' => ['test' => null, 'live' => null],
        'plans' => afsubConfig()['plans'] + ['gold-yearly' => ['level' => 'gold', 'interval' => 'year', 'amount_minor' => 14900, 'currency' => 'EUR',
            'sku' => 'SUB-GOLD-YEARLY']]]);

    expect(afsubRefusal(fn () => afsubCheckout('platinum')))->toBe('unknown_plan')
        ->and(afsubRefusal(fn () => afsubCheckout('silver-monthly', 0)))->toBe('invalid_user')
        ->and(afsubRefusal(fn () => afsubCheckout('silver-monthly', 42, 'form-1', 'staging')))->toBe('invalid_environment')
        ->and(afsubRefusal(fn () => afsubCheckout('silver-monthly', 42, 'bad key!')))->toBe('invalid_intent')
        ->and(afsubRefusal(fn () => afsubCheckout('silver-monthly')))->toBe('no_connection');

    $this->app = afsubBoot(['plans' => afsubConfig()['plans'] + ['gold-yearly' => ['level' => 'gold', 'interval' => 'year', 'amount_minor' => 14900,
        'currency' => 'EUR', 'sku' => 'SUB-GOLD-YEARLY']]]);

    expect(afsubRefusal(fn () => afsubCheckout('gold-yearly')))->toBe('unmapped_price')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->changePlan('00000000-0000-0000-0000-000000000000', 'gold-monthly', 'u')))->toBe('not_found');
});

it('refuses plan changes that are not allowed now', function () {
    $this->app = afsubBoot(['plans' => afsubConfig()['plans'] + ['gold-usd' => ['level' => 'gold', 'interval' => 'month', 'amount_minor' => 1690,
        'currency' => 'USD', 'sku' => 'SUB-GOLD-USD', 'price_refs' => ['test' => 'price_gold_usd']]]]);
    $pending = afsubCheckout();

    expect(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'gold-monthly', 'u')))->toBe('not_linked');

    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($pending));
    afsubDeliver();

    expect(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'gold-monthly', 'u')))->toBe('not_changeable')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->resume($pending, 'u')))->toBe('not_canceled');

    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $pending));
    afsubDeliver();
    afsubSeedRemote($pending);

    expect(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'gold-usd', 'u')))->toBe('currency_mismatch')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'nope', 'u')))->toBe('unknown_plan');

    afsubSubscriptions()->cancel($pending, true, 'u');
    afsubDeliver();

    expect(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'gold-monthly', 'u')))->toBe('resume_first')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->cancel($pending, true, 'u')))->toBe('already_canceled');

    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($pending, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();

    expect(afsubRefusal(fn () => afsubSubscriptions()->changePlan($pending, 'gold-monthly', 'u')))->toBe('past_due');
});

it('reports a change the provider rejects without changing anything', function () {
    $uuid = afsubActive();
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::REJECTED;

    $e = afsubCaught(fn () => afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'u'));
    afsubDeliver();

    expect([$e->refusal, $e->providerCode])->toBe(['provider_rejected', 'card_declined'])
        ->and($e->messageKey())->toBe('aFinaSubscriptions::global.refused_provider_rejected')
        ->and(afsubRow($uuid)->plan_code)->toBe('silver-monthly');
});

it('refuses every command when the package is switched off', function () {
    $this->app = afsubBoot(['enabled' => false]);

    expect(afsubRefusal(fn () => afsubCheckout()))->toBe('disabled');
});

it('lists the subscriptions of a user without provider references', function () {
    $uuid = afsubActive();
    $list = afsubSubscriptions()->forUser('test', 42);

    expect($list)->toBe([[
        'id' => $uuid, 'plan' => 'silver-monthly', 'level' => 'silver', 'status' => 'active', 'current_period_end' => AFSUB_PERIOD_END,
        'cancel_at_period_end' => false, 'pending_plan' => null, 'pending_effective_at' => null, 'pending_upgrade' => null, 'grace_until' => null, 'ended_at' => null,
    ]])->and(json_encode($list))->not->toContain('sub_1')->and(afsubSubscriptions()->forUser('live', 42))->toBe([]);
});

it('has an English message for every refusal code the commands use', function () {
    $messages = require afsubPath('lang/en/global.php');
    preg_match_all("/SubscriptionRefused\\(\\s*'([a-z_]+)'/", file_get_contents(afsubPath('src/Subscriptions/Subscriptions.php')), $direct);
    preg_match_all("/=> '([a-z_]+)',/", file_get_contents(afsubPath('src/Subscriptions/Subscriptions.php')), $mapped);

    foreach (array_unique([...$direct[1], ...array_intersect($mapped[1], ['resume_first', 'past_due', 'not_changeable', 'already_canceled', 'not_cancelable'])]) as $code) {
        expect($messages)->toHaveKey('refused_' . $code);
    }

    expect($messages)->toHaveKeys(['refused_already_canceled', 'refused_not_cancelable', 'remedy_minimisation', 'remedy_config']);
});

it('opens one provider session for two forms of the same member, and refuses another plan while it is open', function () {
    $first = afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/ok', 'https://site.example.test/no', 'tab-1', afsubAddress());
    $second = afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(), 'https://site.example.test/ok', 'https://site.example.test/no', 'tab-2', afsubAddress());

    expect($second->subscriptionId)->toBe($first->subscriptionId)
        ->and($second->redirectUrl)->toBe($first->redirectUrl)
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout'])
        ->and(DB::table('afsub_subscriptions')->count())->toBe(1)
        ->and(afsubRefusal(fn () => afsubCheckout('gold-monthly', 42, 'tab-3')))->toBe('checkout_open')
        ->and(afsubCheckout('gold-monthly', 42, 'tab-3', 'live'))->toBeString();
});

it('lets a new checkout start once the open one expired, and none after the provider linked it', function () {
    $first = afsubCheckout('silver-monthly', 42, 'tab-1');
    $expires = DB::table('afsub_checkouts')->value('expires_at');
    afsubAt('2026-12-07 09:57:00');

    $before = afsubRefusal(fn () => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2026-12-07T09:56:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', 'tab-2', afsubAddress()));
    afsubAt('2026-12-07 10:00:00');
    $after = afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2026-12-07T09:59:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', 'tab-3', afsubAddress())->subscriptionId;
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($after, ['price' => 'price_gold_m', 'occurred_at' => '2026-12-07T09:59:30.000Z']));
    afsubDeliver();

    expect($expires)->toBe('2026-12-07T10:00:00.000Z')
        ->and($before)->toBe('checkout_open')
        ->and($after)->not->toBe($first)
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout', 'checkout'])
        ->and(DB::table('afsub_checkouts')->value('subscription_id'))->toBeNull()
        ->and(afsubRefusal(fn () => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2026-12-07T09:59:00.000Z'),
            'https://site.example.test/ok', 'https://site.example.test/no', 'tab-4', afsubAddress())))->toBe('already_subscribed');
});

it('opens a new checkout with a new provider key when the checkout of the same intent expired', function () {
    $first = afsubCheckout('silver-monthly', 42, 'form-1');
    afsubAt('2026-12-07 10:00:00');
    $retry = fn () => afsubSubscriptions()->checkout(42, 'silver-monthly', 'test', afsubConsent(true, '2026-12', '2026-12-07T09:59:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', 'form-1', afsubAddress());
    $again = $retry();
    $twice = $retry();
    $keys = array_map(static fn ($c) => $c['request']['idempotency_key'], afsubMock()->subscriptionCalls);

    expect($again->subscriptionId)->not->toBe($first)
        ->and($twice->subscriptionId)->toBe($again->subscriptionId)
        ->and($keys)->toHaveCount(2)
        ->and(array_unique($keys))->toHaveCount(2)
        ->and(array_column(array_column(afsubMock()->subscriptionCalls, 'request'), 'local_ref'))->toBe([$first, $again->subscriptionId])
        ->and(afsubRow($first)->intent_key)->toBeNull()
        ->and(afsubRow($again->subscriptionId)->intent_key)->toBe('form-1')
        ->and(DB::table('afsub_consents')->count())->toBe(2)
        ->and(DB::table('afsub_checkouts')->value('subscription_id'))->toBe((int) afsubRow($again->subscriptionId)->id);
});

it('never reuses the intent of a concluded subscription: refused while it gives access, a new checkout once it ended', function () {
    $uuid = afsubActive();
    $calls = count(afsubMock()->subscriptionCalls);
    $refused = afsubRefusal(fn () => afsubCheckout('silver-monthly', 42, 'form-1'));
    $callsAfter = count(afsubMock()->subscriptionCalls);
    $kept = afsubRow($uuid)->intent_key;

    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubAt('2027-01-06 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $new = afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2027-01-06T09:59:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', 'form-1', afsubAddress())->subscriptionId;

    expect($refused)->toBe('already_subscribed')
        ->and($callsAfter)->toBe($calls)
        ->and($kept)->toBe('form-1')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'intent_key' => null])
        ->and($new)->not->toBe($uuid)
        ->and(afsubRow($new))->toMatchObject(['status' => 'incomplete', 'plan_code' => 'gold-monthly', 'intent_key' => 'form-1']);
});

it('keeps a checkout open until the provider session expires when that is later than the ttl', function () {
    $first = afsubCheckout('silver-monthly', 42, 'tab-1');
    $checkouts = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\Checkouts::class);
    // The provider reports its session open a day longer; an earlier report never shortens the ttl.
    $checkouts->extendTo((int) afsubRow($first)->id, '2026-12-08T10:00:00.000Z');
    $checkouts->extendTo((int) afsubRow($first)->id, '2026-12-06T12:00:00.000Z');
    $expires = DB::table('afsub_checkouts')->value('expires_at');
    $other = static fn (string $at) => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', $at),
        'https://site.example.test/ok', 'https://site.example.test/no', 'tab-2', afsubAddress());

    afsubAt('2026-12-07 10:00:00');
    $afterTtl = afsubRefusal(fn () => $other('2026-12-07T09:59:00.000Z'));
    afsubAt('2026-12-08 10:00:00');
    $afterProvider = $other('2026-12-08T09:59:00.000Z')->subscriptionId;

    expect($expires)->toBe('2026-12-08T10:00:00.000Z')
        ->and($afterTtl)->toBe('checkout_open')
        ->and($afterProvider)->not->toBe($first);
});

it('refuses a user id the event contracts would refuse', function () {
    expect(afsubRefusal(fn () => afsubCheckout('silver-monthly', 12345678901)))->toBe('invalid_user')
        ->and(afsubRefusal(fn () => afsubCheckout('silver-monthly', -1)))->toBe('invalid_user')
        ->and(Elcreator\aFinaSubscriptions\Events\AllowanceContract::errors(['local_user_id' => '12345678901']))->toHaveKey('/local_user_id')
        ->and(Elcreator\aFinaSubscriptions\Events\MembershipContract::errors(['local_user_id' => '12345678901']))->toHaveKey('/local_user_id')
        ->and(DB::table('afsub_subscriptions')->count())->toBe(0)
        ->and(afsubMock()->subscriptionCalls)->toBe([]);
});

it('refuses a new checkout while the provider can still bill a subscription that ended here', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-01-13 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $checkout = static fn (string $intent, string $at) => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', $at),
        'https://site.example.test/ok', 'https://site.example.test/no', $intent, afsubAddress());
    $calls = count(afsubMock()->subscriptionCalls);

    $pastDue = afsubRefusal(fn () => $checkout('again-1', '2027-01-13T09:59:00.000Z'));
    // The provider reports it active again before the payment reached the site: still billed, still refused.
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2027-01-13T10:00:00.000Z']));
    afsubDeliver();
    $active = afsubRow($uuid);
    $stillBilled = afsubRefusal(fn () => $checkout('again-2', '2027-01-13T09:59:00.000Z'));
    $callsAfter = count(afsubMock()->subscriptionCalls);

    afsubAt('2027-01-20 10:00:00');
    afsubWebhook('evt_sub_4', 'subscription.deleted', afsubState($uuid, ['status' => 'canceled', 'canceled_at' => '2027-01-20T09:59:00.000Z',
        'occurred_at' => '2027-01-20T09:59:00.000Z']));
    afsubDeliver();
    $new = $checkout('again-3', '2027-01-20T09:59:00.000Z')->subscriptionId;

    expect([$pastDue, $stillBilled])->toBe(['billing_active', 'billing_active'])
        ->and($active)->toMatchObject(['status' => 'ended', 'provider_status' => 'active'])
        ->and($callsAfter)->toBe($calls)
        ->and($new)->not->toBe($uuid)
        ->and(afsubRow($new)->status)->toBe('incomplete');
});

it('lets the member cancel a subscription that ended here while the provider still bills it', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-01-13 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $ended = afsubRow($uuid);
    $checkout = static fn (string $intent) => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2027-01-13T09:59:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', $intent, afsubAddress());
    $before = afsubRefusal(fn () => $checkout('again-1'));
    // Past due at the provider: nothing to stop at a period end.
    $atPeriodEnd = afsubRefusal(fn () => afsubSubscriptions()->cancel($uuid, true, 'u'));

    $result = afsubSubscriptions()->cancel($uuid, false, 'u');
    afsubDeliver();
    $new = $checkout('again-2')->subscriptionId;

    expect($ended)->toMatchObject(['status' => 'ended', 'provider_status' => 'past_due'])
        ->and([$before, $atPeriodEnd])->toBe(['billing_active', 'not_cancelable'])
        ->and($result->action)->toBe(Elcreator\aFinaSubscriptions\Subscriptions\CommandResult::CANCEL_NOW)
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'provider_status' => 'canceled'])
        ->and(afsubRefusal(fn () => afsubSubscriptions()->cancel($uuid, false, 'u')))->toBe('not_cancelable')
        ->and($new)->not->toBe($uuid);
});

it('lets the member stop at the period end a subscription that ended here while the provider reports it active', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-01-13 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    // Active again at the provider for the next period, which the site never got paid for.
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-13T10:00:00.000Z']));
    afsubDeliver();
    afsubMock()->subscriptions['sub_1'] = new Elcreator\aFina\Finance\Data\SubscriptionState('sub_1', 'active', '2027-01-13T10:00:00.000Z', 'prod_silver',
        'price_silver_m', AFSUB_PERIOD_END, '2027-02-06T09:59:00.000Z', false, null, null, 'cus_1', $uuid);
    $ended = afsubRow($uuid);

    afsubSubscriptions()->cancel($uuid, true, 'u');
    $call = afsubMock()->subscriptionCalls[array_key_last(afsubMock()->subscriptionCalls)];
    afsubDeliver();

    expect($ended)->toMatchObject(['status' => 'ended', 'provider_status' => 'active', 'cancel_at_period_end' => 0])
        ->and([$call['method'], $call['request']['at_period_end']])->toBe(['cancel', true])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'provider_status' => 'active', 'cancel_at_period_end' => 1])
        ->and(afsubRefusal(fn () => afsubSubscriptions()->cancel($uuid, true, 'u')))->toBe('already_canceled')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->checkout(42, 'gold-monthly', 'test', afsubConsent(true, '2026-12', '2027-01-13T09:59:00.000Z'),
            'https://site.example.test/ok', 'https://site.example.test/no', 'again-1', afsubAddress())))->toBe('billing_active');
});

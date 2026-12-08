<?php

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Elcreator\aFinaSubscriptions\Subscriptions\ConcurrentChange;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Ticker;
use Illuminate\Container\Container;

const AFSUB_LIVE = 'afinasubscriptions/live/subscriptions.v1';
const AFSUB_TEST = 'afinasubscriptions/test/subscriptions.v1';

it('registers a live and a test consumer of the kernel subscription events with their minimisation policy', function () {
    $app = afsubBoot();
    $registry = $app->make(SubscriptionRegistry::class);

    expect($registry->handledConsumers())->toBe([AFSUB_LIVE, AFSUB_TEST])
        ->and($registry->environment(AFSUB_LIVE))->toBe('live')
        ->and($registry->environment(AFSUB_TEST))->toBe('test')
        ->and($app['config']->get('cms.settings.aFina.minimisation.recipients'))->toBe([AFSUB_LIVE => SubscriptionContract::MINIMISATION,
            AFSUB_TEST => SubscriptionContract::MINIMISATION]);
});

it('keeps an operator-configured policy and registers nothing when switched off', function () {
    $app = afsubBoot();
    $custom = ['mode' => 'allowlist', 'allow' => ['/status'], 'mask' => []];
    $app['config']->set('cms.settings.aFina.minimisation.recipients', [AFSUB_TEST => $custom]);
    $app->make(SubscriptionRegistry::class);

    expect($app['config']->get('cms.settings.aFina.minimisation.recipients')[AFSUB_TEST])->toBe($custom)
        ->and(afsubBoot(['enable' => false])->make(SubscriptionRegistry::class)->handledConsumers())->toBe([]);
});

it('does not touch the database while the provider registers', function () {
    $app = afsubBoot();
    $queries = 0;
    $app['db']->connection()->listen(function () use (&$queries) {
        $queries++;
    });

    (new aFinaSubscriptionsServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($queries)->toBe(0);
});

it('refuses to apply events when the outbox does not join the database transaction', function () {
    $app = afsubBoot();
    $app->instance(Elcreator\aFina\Events\EventPublisher::class, new Elcreator\aFina\Outbox\OutboxPublisher($app->make(SubscriptionRegistry::class),
        'local', 'other'));

    expect(afsubCaught(fn () => $app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class))->getMessage())->toStartWith('OUTBOX_CONNECTION');
})->skip(fn () => !method_exists(Elcreator\aFina\Outbox\OutboxPublisher::class, 'joins'), 'the kernel publisher cannot tell its connection');

it('refuses a write made from a stale copy of a subscription', function () {
    afsubBoot();
    $uuid = afsubCheckout();
    $store = Container::getInstance()->make(SubscriptionStore::class);
    $copy = afsubRow($uuid);
    $store->update($copy, ['attention' => 'one']);

    expect(fn () => $store->update($copy, ['attention' => 'two']))->toThrow(ConcurrentChange::class)
        ->and(afsubRow($uuid)->attention)->toBe('one')
        ->and((int) afsubRow($uuid)->revision)->toBe(2)
        ->and($store->update(afsubRow($uuid), ['attention' => 'one'])->revision)->toBe(2);
});

it('gives a member the highest level of their subscriptions and counts revisions per member', function () {
    $app = afsubBoot();
    $silver = afsubActive();
    afsubSubscriptions()->cancel($silver, false, 'u');
    afsubDeliver();
    $ended = afsubRow($silver)->status;

    afsubAt('2026-12-07 09:00:00');
    $gold = afsubCheckout('gold-monthly', 42, 'form-2');
    afsubWebhook('evt_sub_g', 'subscription.updated', afsubState($gold, ['subscription_id' => 'sub_2', 'price' => 'price_gold_m',
        'occurred_at' => '2026-12-07T08:59:00.000Z']));
    afsubWebhook('evt_in_g', 'invoice.paid', afsubInvoice('in_g', $gold, ['subscription_id' => 'sub_2', 'price' => 'price_gold_m', 'amount_minor' => 1490,
        'occurred_at' => '2026-12-07T08:59:30.000Z']));
    afsubDeliver();

    $events = array_map(static fn ($e) => [$e->payload['revision'], $e->payload['level'] ?? null, $e->payload['reason']], afsubEvents(MembershipContract::TYPE));

    expect($ended)->toBe('ended')
        ->and($events)->toBe([[1, 'silver', 'subscribed'], [2, null, 'ended'], [3, 'gold', 'subscribed']])
        ->and(afsubMember())->toMatchObject(['level' => 'gold', 'revision' => 3])
        ->and(collect(afsubEvents(MembershipContract::TYPE))->pluck('source_entity_id')->unique()->all())->toBe(['test:42']);
});

it('runs a tick that has nothing to do without calling the provider', function () {
    $app = afsubBoot();
    afsubActive();
    $calls = count(afsubMock()->subscriptionCalls);

    expect($app->make(Ticker::class)->run())->toBe(['expired' => 0, 'cancel_requested' => 0, 'reconciled' => 0, 'settled' => 0, 'reallocated' => 0])
        ->and(afsubMock()->subscriptionCalls)->toHaveCount($calls);
});

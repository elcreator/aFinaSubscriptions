<?php

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Elcreator\aFinaSubscriptions\Subscriptions\ConcurrentChange;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Ticker;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

const AFSUB_LIVE = 'afinasubscriptions/live/subscriptions.v1';
const AFSUB_TEST = 'afinasubscriptions/test/subscriptions.v1';

it('registers a live and a test consumer of the kernel subscription and refund events with their minimisation policy', function () {
    $app = afsubBoot();
    $registry = $app->make(SubscriptionRegistry::class);
    $refunds = \Elcreator\aFinaSubscriptions\Delivery\RefundEventsSubscriber::MINIMISATION;

    expect($registry->handledConsumers())->toBe(['afinasubscriptions/live/refunds.v1', AFSUB_LIVE, 'afinasubscriptions/test/refunds.v1', AFSUB_TEST])
        ->and($registry->environment(AFSUB_LIVE))->toBe('live')
        ->and($registry->environment(AFSUB_TEST))->toBe('test')
        ->and($registry->environment('afinasubscriptions/test/refunds.v1'))->toBe('test')
        ->and($app['config']->get('cms.settings.aFina.minimisation.recipients'))->toBe([AFSUB_LIVE => SubscriptionContract::MINIMISATION,
            'afinasubscriptions/live/refunds.v1' => $refunds, AFSUB_TEST => SubscriptionContract::MINIMISATION, 'afinasubscriptions/test/refunds.v1' => $refunds]);
});

it('keeps an operator-configured policy and registers nothing when switched off', function () {
    $app = afsubBoot();
    $custom = ['mode' => 'allowlist', 'allow' => ['/status'], 'mask' => []];
    $app['config']->set('cms.settings.aFina.minimisation.recipients', [AFSUB_TEST => $custom]);
    $app->make(SubscriptionRegistry::class);

    expect($app['config']->get('cms.settings.aFina.minimisation.recipients')[AFSUB_TEST])->toBe($custom)
        ->and(afsubBoot(['enabled' => false])->make(SubscriptionRegistry::class)->handledConsumers())->toBe([]);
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

it('re-applies its own reserved allocations however many unrelated invoices the kernel holds, one that stays reserved last', function () {
    $app = afsubBoot();
    // Held by the kernel for a subscription the package does not know: they fill the first page of held().
    afsubWebhook('evt_in_x1', 'invoice.paid', afsubInvoice('in_x1', null, ['subscription_id' => 'sub_9']));
    afsubWebhook('evt_in_x2', 'invoice.paid', afsubInvoice('in_x2', null, ['subscription_id' => 'sub_9']));
    afsubDeliver();
    $row = afsubRow(afsubCheckout());
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', null));
    afsubDeliver();
    // Its order was reserved before the payment arrived: the kernel still holds the payment's PaymentCaptured.
    DB::table('afsub_periods')->where('invoice_ref', 'in_1')->update(['subscription_id' => $row->id, 'plan_code' => 'silver-monthly', 'status' => 'allocated',
        'order_source' => 'subscriptions', 'order_type' => 'subscription_period', 'order_id' => 'period_1', 'allocation' => 'reserved']);
    $period = DB::table('afsub_periods')->where('invoice_ref', 'in_1')->first();
    $paymentId = DB::table('afina_subscription_invoices')->where('invoice_ref', 'in_1')->value('payment_id');
    // One whose payment never comes stays reserved; tried first, it must not block the other.
    DB::table('afsub_periods')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'environment' => 'test', 'connection_id' => $period->connection_id,
        'invoice_ref' => 'in_never', 'subscription_ref' => 'sub_1', 'subscription_id' => $period->subscription_id, 'billing_reason' => 'cycle',
        'period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z', 'plan_code' => 'silver-monthly', 'amount_minor' => 690,
        'currency' => 'EUR', 'payment_id' => 'pi_never', 'paid_at' => AFSUB_PERIOD_END, 'status' => 'allocated', 'order_source' => 'subscriptions',
        'order_type' => 'subscription_period', 'order_id' => 'never', 'allocation' => 'reserved', 'event_id' => (string) Illuminate\Support\Str::uuid(),
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    $firstHeld = array_column($app->make(Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices::class)->held(2), 'invoice_ref');
    afsubAt('2026-12-07 10:00:00');
    $ticker = $app->make(Ticker::class);

    $runs = [$ticker->run(1)['reallocated'], $ticker->run(1)['reallocated'], $ticker->run(1)['reallocated']];

    expect($firstHeld)->toBe(['in_x1', 'in_x2'])
        ->and($runs)->toBe([0, 1, 0])
        ->and(DB::table('afsub_periods')->where('id', $period->id)->value('allocation'))->toBe('applied')
        ->and(DB::table('afina_payments')->where('id', $paymentId)->value('order_local_id'))->toBe($period->order_id)
        ->and(DB::table('afsub_periods')->where('invoice_ref', 'in_never')->value('allocation'))->toBe('reserved');
});

it('runs a tick that has nothing to do without calling the provider', function () {
    $app = afsubBoot();
    $app['events']->listen(Consents::RECORDED_EVENT, static fn () => null);
    afsubActive();
    $calls = count(afsubMock()->subscriptionCalls);

    expect($app->make(Ticker::class)->run())->toBe(['expired' => 0, 'reconciled' => 0, 'settled' => 0, 'reallocated' => 0,
        'announced' => 0, 'unannounced' => 0, 'purged' => 0, 'addresses_purged' => 0, 'cancels_resumed' => 0, 'cancel_resumes_failed' => 0, 'refunds_failed' => 0, 'refund_lookups_failed' => 0, 'operator_alerts' => 0,
        'mails_queued' => 0, 'mailed' => 0])
        ->and(afsubMock()->subscriptionCalls)->toHaveCount($calls);
});

it('fans its own events out by environment: a test payment never reaches a live consumer', function () {
    $app = afsubBoot();
    $registry = $app->make(SubscriptionRegistry::class);
    $listeners = [];

    foreach (['test', 'live'] as $environment) {
        $listeners[$environment] = new class ($environment) implements Elcreator\aFina\Delivery\EventSubscriberInterface {
            /** @var list<string> */
            public array $seen = [];

            public function __construct(private string $environment)
            {
            }

            public function id(): string
            {
                return 'listener/' . $this->environment;
            }

            public function eventTypes(): array
            {
                return [MembershipContract::TYPE, Elcreator\aFinaSubscriptions\Events\AllowanceContract::TYPE];
            }

            public function handle(Elcreator\aFina\Events\IntegrationEvent $event): Elcreator\aFina\Delivery\DeliveryOutcome
            {
                $this->seen[] = $event->event_type;

                return Elcreator\aFina\Delivery\DeliveryOutcome::succeeded();
            }
        };
        $registry->register($listeners[$environment], '', $environment);
    }

    afsubActive();
    afsubDeliver();

    expect($listeners['test']->seen)->toEqualCanonicalizing([MembershipContract::TYPE, Elcreator\aFinaSubscriptions\Events\AllowanceContract::TYPE])
        ->and($listeners['live']->seen)->toBe([]);
});

it('ignores a failed attempt older than the last payment', function () {
    afsubBoot();
    $uuid = afsubActive();
    afsubWebhook('evt_fail_old', 'invoice.payment_failed', ['payment_id' => 'pi_in_0', 'invoice_id' => 'in_0', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'failure_code' => 'card_declined', 'occurred_at' => '2026-12-06T09:59:10.000Z']);
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['failing_since' => null, 'status' => 'active'])
        ->and(collect(afsubDeliveries())->firstWhere(0, 'SubscriptionInvoiceFailed')[1])->toBe('succeeded');
});

it('registers module, command, consumers, MCP tools and consent listener when enabled', function () {
    require_once dirname(__DIR__) . '/Support/McpStubs.php';
    $app = afsubBoot();
    $app->instance(EvolutionCMS\eMCP\Services\ToolRegistry::class, $tools = new EvolutionCMS\eMCP\Services\ToolRegistry());
    (new aFinaSubscriptionsServiceProvider($app))->boot();

    expect($app->modules)->toBe(['aFinaSubscriptions'])
        ->and($tools->toolsFor('content'))->not->toBe([])
        ->and($app->make(SubscriptionRegistry::class)->handledConsumers())->not->toBe([])
        ->and($app['events']->hasListeners(Elcreator\aFinaSubscriptions\Withdrawal\Consents::RECORDED_EVENT))->toBeTrue();
});

it('registers nothing in the core but the data-subject listener when switched off', function () {
    require_once dirname(__DIR__) . '/Support/McpStubs.php';
    $app = afsubBoot(['enabled' => false]);
    $app->instance(EvolutionCMS\eMCP\Services\ToolRegistry::class, $tools = new EvolutionCMS\eMCP\Services\ToolRegistry());
    (new aFinaSubscriptionsServiceProvider($app))->boot();

    expect($app->modules)->toBe([])
        ->and($tools->toolsFor('content'))->toBe([])
        ->and($app->make(SubscriptionRegistry::class)->handledConsumers())->toBe([])
        ->and($app['events']->hasListeners(Elcreator\aFinaSubscriptions\Withdrawal\Consents::RECORDED_EVENT))->toBeFalse()
        // Stored data stays subject to export and erasure.
        ->and($app['events']->hasListeners(Elcreator\aFinaSubscriptions\Privacy\SubjectListener::EVENT))->toBeTrue();
});

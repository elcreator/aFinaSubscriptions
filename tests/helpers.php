<?php

use Carbon\Carbon;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\PendingChange;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionStates;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Elcreator\aFina\Finance\Webhooks\WebhookResponse;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Subscriptions\Subscriptions;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalConsent;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/** Shared setup for the suite. Helpers are prefixed `afsub`. Demo values only: the webhook secret is a fixture. */

const AFSUB_SECRET = 'whsec_demo_fixture';
const AFSUB_NOW = '2026-12-06 10:00:00';
const AFSUB_PERIOD_START = '2026-12-06T09:59:00.000Z';
const AFSUB_PERIOD_END = '2027-01-06T09:59:00.000Z';

function afsubPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** The plans of the demo stand: two levels, three plans, prices of the test connection. */
function afsubConfig(): array
{
    return [
        'levels' => ['silver', 'gold'],
        'plans' => [
            'silver-monthly' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 690, 'currency' => 'EUR', 'sku' => 'SUB-SILVER-MONTHLY',
                'title' => 'Silver, monthly', 'price_refs' => ['test' => 'price_silver_m', 'live' => 'price_silver_m_live'], 'allowances' => ['downloads' => 1]],
            'silver-yearly' => ['level' => 'silver', 'interval' => 'year', 'amount_minor' => 6900, 'currency' => 'EUR', 'sku' => 'SUB-SILVER-YEARLY',
                'title' => 'Silver, yearly', 'price_refs' => ['test' => 'price_silver_y'], 'allowances' => ['downloads' => 12]],
            'gold-monthly' => ['level' => 'gold', 'interval' => 'month', 'amount_minor' => 1490, 'currency' => 'EUR', 'sku' => 'SUB-GOLD-MONTHLY',
                'title' => 'Gold, monthly', 'price_refs' => ['test' => 'price_gold_m', 'live' => 'price_gold_m_live']],
        ],
        'tax' => ['rate_bp' => 2300],
        'withdrawal' => ['period_days' => 14, 'text_version' => '2026-12'],
        'orders' => ['writer' => 'records'],
    ];
}

function afsubCatalog(): \Elcreator\aFinaSubscriptions\Plans\PlanCatalog
{
    return \Elcreator\aFinaSubscriptions\Plans\PlanCatalog::fromConfig(afsubConfig()['levels'], afsubConfig()['plans']);
}

/**
 * A fresh container: in-memory SQLite from the kernel's and the package's migrations, aFina Finance with the
 * kernel's simulated recurring provider and a test and a live connection, and the package provider registered.
 *
 * @param array<string, mixed> $config overrides of `cms.settings.aFinaSubscriptions`
 */
function afsubBoot(array $config = []): Container
{
    $container = new AfsubTestContainer();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    // A second database, to see what happens when the outbox writes elsewhere.
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'other');
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));
    $container->instance('events', new Dispatcher($container));
    Carbon::setTestNow(AFSUB_NOW);
    AfsubTestCore::$config = [];
    AfsubTestCore::$loginUserId = 0;
    AfsubTestCore::$permissions = [];

    // Each require of a migration declares a new anonymous class that is never freed: load each once.
    static $migrations = [];
    $files = glob(AFSUB_AFINA_PATH . '/database/migrations/*.php') ?: [];
    sort($files);
    $own = glob(afsubPath('database/migrations/*.php')) ?: [];
    sort($own);

    foreach ([...$files, ...$own] as $file) {
        ($migrations[$file] ??= require $file)->up();
    }

    $loader = new FileLoader(new Filesystem(), afsubPath('lang'));
    $loader->addNamespace('aFinaSubscriptions', afsubPath('lang'));
    $container->instance('translator', new Translator($loader, 'en'));

    $container->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $container->singleton(ConnectionRepository::class);
    $container->singleton(SubscriptionRegistry::class);
    $container->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $container->singleton(OperationRunner::class, static fn () => new DatabaseOperationRunner(60));
    $container->singleton(ProviderRegistry::class);
    $container->singleton(SubscriptionInvoices::class);
    $container->singleton(SubscriptionStates::class);
    $container->singleton(RecurringPayments::class);
    $container->singleton(PaymentRefunder::class);
    $container->make(ProviderRegistry::class)->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    $test = afsubConnection('test');
    $live = afsubConnection('live');

    (new aFinaSubscriptionsServiceProvider($container))->register();

    foreach ([...afsubConfig(), 'connections' => ['test' => $test->id(), 'live' => $live->id()], ...$config] as $key => $value) {
        $container['config']->set('cms.settings.aFinaSubscriptions.' . $key, $value);
    }

    return $container;
}

/** The container plus what console commands ask of the application. */
final class AfsubTestContainer extends Container
{
    /** @var list<string> */
    public array $modules = [];

    public function registerRoutingModule(string $name, string $routes, string $icon): void
    {
        $this->modules[] = $name;
    }

    public function runningUnitTests(): bool
    {
        return true;
    }
}

function afsubConnection(string $environment): Connection
{
    $repo = Container::getInstance()->make(ConnectionRepository::class);
    $connection = $repo->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', $environment, 'acct_demo', 'active'));

    return $repo->replaceCredentials($connection->id(), 0, ['webhook_secret' => AFSUB_SECRET . '_' . $environment]);
}

function afsubConnectionFor(string $environment = 'test'): Connection
{
    $list = Container::getInstance()->make(ConnectionRepository::class)->list(MockPaymentProvider::ID);

    return array_values(array_filter($list, static fn (Connection $c) => $c->environment() === $environment))[0];
}

function afsubMock(): MockPaymentProvider
{
    return Container::getInstance()->make(ProviderRegistry::class)->provider(MockPaymentProvider::ID);
}

/** Posts a signed notification of the simulated provider to the connection's Finance webhook. */
function afsubWebhook(string $eventId, string $type, array $data, string $environment = 'test'): WebhookResponse
{
    $body = json_encode(['id' => $eventId, 'type' => $type, 'livemode' => $environment === 'live', 'account' => 'acct_demo', 'data' => $data],
        JSON_UNESCAPED_SLASHES);
    $headers = ['X-Mock-Signature' => MockPaymentProvider::sign($body, AFSUB_SECRET . '_' . $environment, Carbon::now()->getTimestamp())];

    return Container::getInstance()->make(WebhookReceiver::class)->receive(afsubConnectionFor($environment)->publicId(), $body, $headers);
}

/** A subscription state notification of the simulated provider. */
function afsubState(string $localRef, array $extra = []): array
{
    return $extra + [
        'subscription_id' => 'sub_1',
        'status' => 'active',
        'plan' => 'prod_silver',
        'price' => 'price_silver_m',
        'period_start' => AFSUB_PERIOD_START,
        'period_end' => AFSUB_PERIOD_END,
        'customer' => 'cus_1',
        'local_ref' => $localRef,
        'occurred_at' => '2026-12-06T09:59:00.000Z',
    ];
}

/** A paid invoice notification of the simulated provider. */
function afsubInvoice(string $invoice, ?string $localRef, array $extra = []): array
{
    return $extra + array_filter([
        'payment_id' => 'pi_' . $invoice,
        'capture_id' => 'ch_' . $invoice,
        'amount_minor' => 690,
        'currency' => 'EUR',
        'method' => 'card',
        'occurred_at' => '2026-12-06T09:59:30.000Z',
        'invoice_id' => $invoice,
        'subscription_id' => 'sub_1',
        'billing_reason' => 'create',
        'period_start' => AFSUB_PERIOD_START,
        'period_end' => AFSUB_PERIOD_END,
        'plan' => 'prod_silver',
        'price' => 'price_silver_m',
        'local_ref' => $localRef,
    ], static fn ($v) => $v !== null);
}

/** Runs due deliveries the way `afina:deliver` does, through the minimisation policies installed in config. */
function afsubDeliver(int $limit = 100): Elcreator\aFina\Delivery\DeliveryReport
{
    $app = Container::getInstance();

    return (new DeliveryWorker($app->make(SubscriptionRegistry::class), new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50,
        minimiser: Minimiser::fromConfig((array) $app['config']->get('cms.settings.aFina.minimisation', []))))->run($limit);
}

/** @return list<IntegrationEvent> events of the type (all when null), in stream order */
function afsubEvents(?string $type = null): array
{
    return DB::table('afina_events')->when($type !== null, static fn ($q) => $q->where('event_type', $type))->orderBy('stream_seq')
        ->pluck('event_id')->map(static fn ($id) => (new EventStore())->find($id)->event)->all();
}

/** Outcome of the package's consumer for each event it got: event type => list of status. */
function afsubDeliveries(string $environment = 'test'): array
{
    return DB::table('afina_deliveries as d')->join('afina_events as e', 'e.event_id', '=', 'd.event_id')
        ->where('d.consumer_id', 'afinasubscriptions/' . $environment . '/subscriptions.v1')->orderBy('e.stream_seq')
        ->get(['e.event_type', 'd.status', 'd.last_error'])->map(static fn ($r) => [$r->event_type, $r->status, $r->last_error])->all();
}

function afsubSubscriptions(): Subscriptions
{
    return Container::getInstance()->make(Subscriptions::class);
}

function afsubConsent(bool $accepted = true, string $version = '2026-12', string $at = '2026-12-06T09:58:00.000Z'): WithdrawalConsent
{
    return new WithdrawalConsent($accepted, $version, $at);
}

/** The payer's address given with a checkout; a fresh site requires one (aFina's address rule). */
function afsubAddress(array $changes = []): PostalAddress
{
    return new PostalAddress(...($changes + ['line1' => 'Hlavna 1', 'city' => 'Bratislava', 'postcode' => '811 01', 'country' => 'SK']));
}

/** Starts a checkout for user 42 and returns the local subscription uuid (the provider's local_ref). */
function afsubCheckout(string $plan = 'silver-monthly', int $user = 42, string $intent = 'form-1', string $environment = 'test'): string
{
    return afsubSubscriptions()->checkout($user, $plan, $environment, afsubConsent(), 'https://site.example.test/thanks', 'https://site.example.test/plans',
        $intent, afsubAddress())->subscriptionId;
}

/** Checkout, provider state and paid first invoice, delivered: an active subscription of user 42. */
function afsubActive(string $plan = 'silver-monthly', string $price = 'price_silver_m', int $amount = 690): string
{
    $uuid = afsubCheckout($plan);
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid, ['price' => $price]));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid, ['price' => $price, 'amount_minor' => $amount]));
    afsubDeliver();
    afsubSeedRemote($uuid, $price);

    return $uuid;
}

/** Seeds the simulated provider with the subscription, so changes through RecurringPayments reach it. */
function afsubSeedRemote(string $localRef, string $price = 'price_silver_m', string $observed = '2026-12-06T09:59:00.000Z', ?PendingChange $pending = null): void
{
    afsubMock()->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', $observed, 'prod_silver', $price, AFSUB_PERIOD_START, AFSUB_PERIOD_END,
        false, null, $pending, 'cus_1', $localRef);
}

function afsubRow(string $uuid): object
{
    return DB::table('afsub_subscriptions')->where('uuid', $uuid)->first();
}

function afsubMember(int $user = 42, string $environment = 'test'): ?object
{
    return DB::table('afsub_members')->where('environment', $environment)->where('local_user_id', (string) $user)->first();
}

/** Moves the test clock to a time (RFC 3339 or anything Carbon reads). */
function afsubAt(string $time): void
{
    Carbon::setTestNow(Carbon::parse($time));
}

function afsubCaught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected an exception.');
}

/** The refusal code of a command that must be refused. */
function afsubRefusal(callable $call): string
{
    $e = afsubCaught($call);

    expect($e)->toBeInstanceOf(\Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused::class);

    return $e->refusal;
}

function afsubRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** An active subscription of user 42 with a renewal (in_2) paid only by webhook. */
function afsubRenewed(): string
{
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();
    afsubMock()->subscriptions['sub_1'] = new SubscriptionState('sub_1', 'active', '2027-01-06T09:59:10.000Z', 'prod_silver',
        'price_silver_m', AFSUB_PERIOD_END, '2027-02-06T09:59:00.000Z', false, null, null, 'cus_1', $uuid);

    return $uuid;
}

function afsubPeriod(string $invoice): object
{
    return DB::table('afsub_periods')->where('invoice_ref', $invoice)->first();
}

/** A refund made in the provider's dashboard, reported by webhook only. */
function afsubDashboardRefund(string $invoice, int $amount, string $refundId = 're_dash_1'): void
{
    $period = afsubPeriod($invoice);
    afsubWebhook('evt_' . $refundId, 'refund.succeeded', ['payment_id' => 'pi_' . $invoice, 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_' . $invoice,
        'amount_minor' => $amount, 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2027-01-06T09:59:50.000Z', 'refund_id' => $refundId]);
}

/** The kernel learns that the period's refund, pending at the provider, failed. */
function afsubRefundFailedLater(string $invoice, int $index = 0): void
{
    $period = afsubPeriod($invoice);
    $request = afsubMock()->refunds[$index];
    afsubWebhook('evt_rf_' . $index, 'refund.failed', ['payment_id' => 'pi_' . $invoice, 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_' . $invoice,
        'amount_minor' => $request['money']['amount_minor'], 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2027-01-10T12:30:00.000Z',
        'refund_id' => 're_mock_' . substr(hash('sha256', $request['idempotency_key']), 0, 16), 'failure_code' => 'expired_card']);
}

/**
 * Stops the process once at the first refund-row update that writes $column: the exception escapes like a crash,
 * leaving the database as it was just before that write.
 */
function afsubStopBefore(string $column): void
{
    $armed = true;
    Illuminate\Support\Facades\DB::connection()->beforeExecuting(static function (string $sql) use (&$armed, $column) {
        if ($armed && str_starts_with($sql, 'update "afsub_refunds" set "' . $column . '"')) {
            $armed = false;

            throw new RuntimeException('process stopped');
        }
    });
}

/** A refund that ended access, then the process stopped before the provider cancel was asked. */
function afsubInterruptedRefund(string $stopBefore = 'provider_cancel'): string
{
    $uuid = afsubRenewed();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    afsubAt('2027-01-10 12:00:00');
    afsubStopBefore($stopBefore);
    $stopped = afsubCaught(fn () => Illuminate\Container\Container::getInstance()->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class)->endNow($uuid, 'Ended'));

    if (!$stopped instanceof RuntimeException || $stopped->getMessage() !== 'process stopped') {
        throw new LogicException('The refund did not stop where expected: ' . $stopped::class);
    }

    return $uuid;
}

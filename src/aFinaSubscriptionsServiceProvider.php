<?php

namespace Elcreator\aFinaSubscriptions;

use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFinaSubscriptions\Console\TickCommand;
use Elcreator\aFinaSubscriptions\Console\WithdrawalsCommand;
use Elcreator\aFinaSubscriptions\Delivery\KernelEventsSubscriber;
use Elcreator\aFinaSubscriptions\Delivery\RefundEventsSubscriber;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Mail\EvoMailer;
use Elcreator\aFinaSubscriptions\Mail\EvoRecipients;
use Elcreator\aFinaSubscriptions\Mail\Mailer;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Mail\PackageMailer;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrders;
use Elcreator\aFinaSubscriptions\Orders\PeriodRecords;
use Elcreator\aFinaSubscriptions\Orders\UnavailablePeriodOrders;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Privacy\SubjectData;
use Elcreator\aFinaSubscriptions\Privacy\SubjectListener;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\RefundEvents;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\SCommerce\ElectronicPlans;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Elcreator\aFinaSubscriptions\Security\Gate;
use Elcreator\aFinaSubscriptions\Subscriptions\Checkouts;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Subscriptions\Subscriptions;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Outbox;
use Elcreator\aFinaSubscriptions\Support\SystemClock;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Elcreator\aFinaSubscriptions\Withdrawal\Holidays;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalReview;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * Subscriptions on the aFina kernel: plans from config, state from the kernel's subscription events, one order
 * per paid period, and the member level for other packages. Talks to payment providers only through aFina; the
 * kernel wiring is done in register(), because the delivery worker resolves the registry before any boot().
 */
class aFinaSubscriptionsServiceProvider extends ServiceProvider
{
    /** Translation namespace and the config key under `cms.settings`. */
    public const NAME = 'aFinaSubscriptions';
    public const VERSION = '0.1.0';
    /** Font Awesome 5 icon of the module menu entry. */
    public const MODULE_ICON = 'fa fa-id-card';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFinaSubscriptions.php', 'cms.settings.' . self::NAME);
        $config = static fn ($app): array => (array) $app['config']->get('cms.settings.' . self::NAME, []);

        $this->app->singleton(Settings::class, static fn ($app) => Settings::fromConfig($config($app)));
        $this->app->singleton(PlanCatalog::class, static fn ($app) => PlanCatalog::fromConfig((array) ($config($app)['levels'] ?? []), (array) ($config($app)['plans'] ?? [])));
        $this->app->singleton(PriceRefs::class, static fn ($app) => new PriceRefs($app->make(PlanCatalog::class),
            static fn (): ?MappingRepository => class_exists(MappingRepository::class) ? $app->make(MappingRepository::class) : null));

        if (!$this->app->bound(Clock::class)) {
            $this->app->singleton(Clock::class, SystemClock::class);
        }

        $this->app->singleton(SubscriptionStore::class);
        $this->app->singleton(Consents::class);
        $this->app->singleton(Holidays::class, static fn ($app) => new Holidays($app->make(Settings::class)->sellerCountry, $app->make(Settings::class)->holidays));
        $this->app->singleton(WithdrawalWindow::class);
        $this->app->singleton(WithdrawalReview::class, static fn ($app) => new WithdrawalReview($app->make(WithdrawalWindow::class), $app->make(Holidays::class),
            $app->make(Settings::class), $app->make(Clock::class), static fn () => $app->make(RefundRequests::class)));
        $this->app->singleton(Members::class);
        $this->app->singleton(Checkouts::class);
        $this->app->singleton(History::class);
        $this->app->singleton(PayerAddresses::class, static fn ($app) => new PayerAddresses(static fn (): AddressRule => $app->make(AddressRule::class)));

        // Stored subscriptions stay subject to export and erasure even while the package is switched off.
        if ($this->app->bound('events')) {
            $this->app->make('events')->listen(SubjectListener::EVENT, new SubjectListener(fn (): SubjectData => new SubjectData($this->app->make(Clock::class),
                fn (string $userId, string $actor) => $this->app->make(Subscriptions::class)->expireCheckouts($userId, $actor),
                fn (string $userId): int => self::forgetMails($this->app, $userId))));
        }

        if (!$this->app->bound(Mailer::class)) {
            $this->app->singleton(Mailer::class, EvoMailer::class);
        }

        if (!$this->app->bound(Recipients::class)) {
            $this->app->singleton(Recipients::class, EvoRecipients::class);
        }

        $this->app->singleton(Mails::class, static fn ($app) => new Mails($app->make(SubscriptionStore::class), $app->make(PlanCatalog::class),
            $app->make(Consents::class), $app->make(Settings::class), $app->make(Clock::class), static fn () => $app->make(Mailer::class),
            static fn () => $app->make(Recipients::class),
            // Bound by an aFina that sends the mails of packages.
            static fn (): ?PackageMailer => $app->bound(PackageMails::class) ? new PackageMailer($app->make(PackageMails::class)) : null));

        if (!$this->app->bound(PeriodOrders::class)) {
            $this->app->singleton(PeriodOrders::class, static fn ($app) => self::orders($app));
        }

        $this->app->singleton(PeriodSettler::class);
        $this->app->singleton(StateApplier::class, static function ($app) {
            Outbox::assertJoins($app->make(EventPublisher::class));

            return new StateApplier($app->make(PriceRefs::class), $app->make(SubscriptionStore::class), $app->make(Members::class),
                $app->make(PeriodSettler::class), $app->make(Settings::class), $app->make(Clock::class), $app->make(PlanCatalog::class),
                $app->make(Checkouts::class), $app->make(Consents::class), $app->make(History::class), $app->make(Mails::class));
        });
        $this->app->singleton(Subscriptions::class, static fn ($app) => new Subscriptions(
            $app->make(PlanCatalog::class),
            $app->make(PriceRefs::class),
            $app->make(SubscriptionStore::class),
            $app->make(Consents::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            static fn () => $app->make(RecurringPayments::class),
            static fn () => $app->make(ConnectionRepository::class),
            $app->make(Members::class),
            $app->make(Checkouts::class),
            $app->make(PayerAddresses::class),
        ));
        if (!$this->app->bound(Gate::class)) {
            $this->app->singleton(Gate::class, static fn () => new Gate());
        }

        $this->app->singleton(Refunds::class, static fn ($app) => new Refunds(
            $app->make(SubscriptionStore::class),
            $app->make(StateApplier::class),
            $app->make(WithdrawalWindow::class),
            $app->make(Gate::class),
            $app->make(Clock::class),
            static fn () => $app->make(PaymentRefunder::class),
            static fn () => $app->make(RefundQueries::class),
            static fn () => $app->make(RecurringPayments::class),
            static fn () => $app->make(ConnectionRepository::class),
            static fn () => $app->make(RefundRequests::class),
            $app->make(Consents::class),
            $app->make(History::class),
        ));
        $this->app->singleton(Revocations::class, static function ($app) {
            Outbox::assertJoins($app->make(EventPublisher::class));

            return new Revocations($app->make(SubscriptionStore::class), $app->make(EventPublisher::class));
        });
        $this->app->singleton(RefundEvents::class, static fn ($app) => new RefundEvents($app->make(Revocations::class), $app->make(Clock::class),
            $app->make(Mails::class), static fn () => $app->make(Refunds::class), (int) $app['config']->get('cms.settings.aFina.finance.refund_bank_days', 10)));
        $this->app->singleton(Reads::class, static fn ($app) => new Reads(
            $app->make(PlanCatalog::class),
            $app->make(PriceRefs::class),
            $app->make(SubscriptionStore::class),
            $app->make(History::class),
            $app->make(Mails::class),
            $app->make(Refunds::class),
            $app->make(Consents::class),
            $app->make(WithdrawalWindow::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            static fn () => $app->make(RefundQueries::class),
            static fn () => $app->make(Recipients::class),
            $app->make(Revocations::class),
            $app->make(PayerAddresses::class),
            $app->make(WithdrawalReview::class),
        ));
        $this->app->singleton(Ticker::class, static fn ($app) => new Ticker(
            $app->make(StateApplier::class),
            $app->make(SubscriptionStore::class),
            $app->make(Settings::class),
            $app->make(Clock::class),
            static fn () => $app->make(RecurringPayments::class),
            static fn () => $app->make(ConnectionRepository::class),
            static fn () => $app->make(SubscriptionInvoices::class),
            $app->make(Consents::class),
            $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
            $app->make(Mails::class),
            $app->make(Refunds::class),
            $app->make(PayerAddresses::class),
        ));

        // Consumers go in when the registry appears, in every process: before the worker reads the minimisation policy.
        $subscribe = fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app);

        if ($this->app->resolved(SubscriptionRegistry::class)) {
            $subscribe($this->app->make(SubscriptionRegistry::class), $this->app);
        } else {
            $this->app->afterResolving(SubscriptionRegistry::class, $subscribe);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadViewsFrom(dirname(__DIR__) . '/views', self::NAME);

        // Off: nothing else reaches the core; only the data-subject listener of register() stays.
        if (!$this->app->make(Settings::class)->enabled) {
            return;
        }

        // The module under Modules: registerRoutingModule() refuses outside the backend and adds the mgr middleware and the module ACL.
        if ((bool) $this->app['config']->get('cms.settings.' . self::NAME . '.manager.enabled', true) && method_exists($this->app, 'registerRoutingModule')) {
            $this->app->registerRoutingModule(self::NAME, dirname(__DIR__) . '/routes/manager.php', self::MODULE_ICON);
        }
        $this->commands([TickCommand::class, WithdrawalsCommand::class]);

        if (class_exists(Schedules::class)) {
            Schedules::everyMinute($this->app, TickCommand::NAME);
        }

        ElectronicPlans::declare($this->app, self::NAME);
        self::listenForConsents($this->app);
        self::registerMcpTools($this->app);
    }

    /** Offers the tools to AI agents when eMCP is installed with the markers that gate them; nothing loads otherwise. */
    public static function registerMcpTools(Container $app): bool
    {
        if (!(bool) $app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true) || !Mcp\Availability::available()) {
            return false;
        }

        // An eMCP from before SpendsMoney: the tools that carry it must still load.
        if (!interface_exists('EvolutionCMS\eMCP\Contracts\SpendsMoney')) {
            class_alias(Mcp\Compat\SpendsMoney::class, 'EvolutionCMS\eMCP\Contracts\SpendsMoney');
        }

        $app->make(Mcp\Availability::REGISTRY)->register(new Mcp\ToolProvider());

        return true;
    }

    /**
     * The package sends the consent confirmation itself: it listens to its own ConsentRecorded outbox event. In boot(),
     * so the delivery worker announces it from a booted process; a listener that throws keeps it pending (R01).
     */
    public static function listenForConsents(Container $app): void
    {
        if (!$app->make(Mails::class)->enabled(Mails::CONSENT) || !$app->bound('events')) {
            return;
        }

        $app->make('events')->listen(Consents::RECORDED_EVENT, static function (array $confirmation) use ($app): void {
            $app->make(Mails::class)->consentRecorded($confirmation);
        });
    }

    /**
     * Removes the member's address from aFina's records of sent mails. aFina finds them by the address only, and an erasure
     * by user id does not name it.
     *
     * @return int records changed
     */
    private static function forgetMails(Container $app, string $userId): int
    {
        if (!$app->bound(PackageMails::class) || !$app->make(PackageMails::class)->installed()) {
            return 0;
        }

        $addresses = array_map(static fn (string $environment): ?string => $app->make(Recipients::class)->email($environment, $userId), ['live', 'test']);

        return array_sum(array_map(static fn (string $address): int => $app->make(PackageMails::class)->forget($address), array_unique(array_filter($addresses))));
    }

    /** The order writer: sCommerce when configured or available (PHP 8.4), else period records of this package. */
    public static function orders(Container $app): PeriodOrders
    {
        $writer = $app->make(Settings::class)->writer;
        $scommerce = SCommercePeriodOrders::supported();

        return match (true) {
            $writer === 'records' => new PeriodRecords(),
            $scommerce && $writer !== 'records' => new SCommercePeriodOrders($app->make(ConnectionRepository::class), $app->make(Settings::class),
                $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null),
            $writer === 'scommerce' => new UnavailablePeriodOrders('scommerce'),
            default => new PeriodRecords(),
        };
    }

    /** A live and a test consumer: a test connection's events never change live subscriptions. */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        if (!(bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', true)) {
            return;
        }

        foreach (['live', 'test'] as $environment) {
            (new KernelEventsSubscriber($environment, static fn () => $app->make(StateApplier::class)))->register($registry, $app['config']);
            (new RefundEventsSubscriber($environment, static fn () => $app->make(RefundEvents::class)))->register($registry, $app['config']);
        }
    }
}

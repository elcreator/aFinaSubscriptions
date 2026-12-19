<?php

use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\SCommerce\ElectronicDelivery;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrder;
use Elcreator\aFinaSubscriptions\Plans\InvalidPlanConfig;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Elcreator\aFinaSubscriptions\Settings;
use Illuminate\Container\Container;
use Psr\Log\AbstractLogger;
use Seiger\sCommerce\Models\sOrder;

/** The writer is built directly, so these run on PHP 8.3 too: only the stubs stand in for sCommerce. */
beforeEach(function () {
    require_once dirname(__DIR__) . '/Support/SCommerceStubs.php';
    require_once dirname(__DIR__) . '/Support/McpStubs.php'; // boot() registers the MCP tools
    sOrder::$missing = [];
});

function afsubElectronicKernel(): bool
{
    return class_exists(ElectronicDelivery::class);
}

/** Boots with changed plan keys and, as aFina does, one delivery service from the aFina settings. */
function afsubElectronicBoot(array $plan = [], array $afina = []): Container
{
    $plans = afsubConfig()['plans'];
    $plans['silver-monthly'] = $plan + $plans['silver-monthly'];
    $app = afsubBoot(['plans' => $plans]);
    afsubOrdersTable();

    if (afsubElectronicKernel()) {
        $app->singleton(ElectronicReasons::class);
        $app->singleton(ElectronicDelivery::class, static fn ($app) => ElectronicDelivery::fromSettings($afina, $app->make(ElectronicReasons::class)));
    }

    return $app;
}

function afsubPeriodOrder(Container $app, string $environment = 'test', ?AbstractLogger $logger = null): sOrder
{
    (new SCommercePeriodOrders($app->make(ConnectionRepository::class), $app->make(Settings::class), $logger))->create(new PeriodOrder('p', $environment,
        afsubConnectionFor($environment)->id(), 'in_1', 'u', '42', $app->make(PlanCatalog::class)->get('silver-monthly'), 'create', null, null, 690, 'EUR'));

    return sOrder::query()->sole();
}

function afsubCartLine(array $line): OrderLine
{
    return OrderMapper::lines([$line + ['requires_shipping' => false]], 'EUR')[0];
}

it('delivers a period order electronically as a subscription, in the language of the site', function () {
    $app = afsubElectronicBoot();
    AfsubTestCore::$config['locale'] = 'uk';
    $order = afsubPeriodOrder($app);

    expect($order->lang)->toBe('uk')->and($order->products[0]['requires_shipping'])->toBeFalse();

    if (afsubElectronicKernel()) {
        expect($order->products[0]['electronic_reason'])->toBe('subscription')
            ->and($order->delivery_info)->toBe(['method' => 'electronic', 'title' => 'Electronically', 'required' => false, 'cost' => 0]);
    } else {
        expect($order->products[0])->not->toHaveKey('electronic_reason')->and($order->delivery_info)->toBe([]);
    }
});

it('names no electronic delivery for a plan of goods or of a service done on site', function () {
    $order = afsubPeriodOrder(afsubElectronicBoot(['electronic' => false]));

    expect($order->products[0])->not->toHaveKey('electronic_reason')->and($order->delivery_info)->toBe([]);
});

it('leaves the delivery empty when the shop switched electronic delivery off', function () {
    $order = afsubPeriodOrder(afsubElectronicBoot([], ['scommerce' => ['electronic_delivery' => 'off']]));

    expect($order->delivery_info)->toBe([])->and($order->products[0]['electronic_reason'])->toBe('subscription');
})->skip(fn () => !afsubElectronicKernel(), 'this aFina has no electronic delivery');

it('writes the order of a paid period also when aFina fails to mark it', function () {
    $app = afsubElectronicBoot();
    $app->singleton(ElectronicDelivery::class, static fn () => throw new RuntimeException('broken'));
    $logger = new class extends AbstractLogger {
        public array $seen = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->seen[] = [$level, $context['exception']];
        }
    };

    expect(afsubPeriodOrder($app, 'test', $logger)->delivery_info)->toBe([])
        ->and($logger->seen)->toBe([['warning', RuntimeException::class]]);
})->skip(fn () => !afsubElectronicKernel(), 'this aFina has no electronic delivery');

it('declares plan products of a cart and earlier period orders as subscriptions', function () {
    $app = afsubElectronicBoot(['product_id' => 7]);
    (new aFinaSubscriptionsServiceProvider($app))->boot();
    $reason = static fn (array $line) => $app->make(ElectronicReasons::class)->of(afsubCartLine($line));

    expect($reason(['product_id' => 7, 'sku' => 'OTHER']))->toBe('subscription')
        ->and($reason(['product_id' => 7, 'sku' => 'SUB-SILVER-MONTHLY']))->toBe('subscription')
        ->and($reason(['product_id' => 9, 'sku' => 'SUB-GOLD-MONTHLY']))->toBe('subscription')
        // The plan names product 7, so another product with its SKU is not the plan.
        ->and($reason(['product_id' => 9, 'sku' => 'SUB-SILVER-MONTHLY']))->toBeNull()
        ->and($reason(['product_id' => 9, 'sku' => 'MUG']))->toBeNull()
        ->and($reason(['product_id' => 0, 'sku' => '']))->toBeNull()
        ->and($reason(['product_id' => 0, 'sku' => 'RENAMED', 'line_key' => 'afsub:silver-monthly']))->toBe('subscription')
        ->and($reason(['product_id' => 0, 'sku' => 'GONE', 'line_key' => 'afsub:removed']))->toBeNull();
})->skip(fn () => !afsubElectronicKernel(), 'this aFina has no electronic delivery');

it('declares no line of a plan that is not electronic', function () {
    $app = afsubElectronicBoot(['product_id' => 7, 'electronic' => false]);
    (new aFinaSubscriptionsServiceProvider($app))->boot();
    $reason = static fn (array $line) => $app->make(ElectronicReasons::class)->of(afsubCartLine($line));

    expect($reason(['product_id' => 7, 'sku' => 'SUB-SILVER-MONTHLY']))->toBeNull()
        ->and($reason(['product_id' => 7, 'line_key' => 'afsub:silver-monthly']))->toBeNull()
        ->and($reason(['product_id' => 9, 'sku' => 'SUB-GOLD-MONTHLY']))->toBe('subscription');
})->skip(fn () => !afsubElectronicKernel(), 'this aFina has no electronic delivery');

it('declares nothing while the package is switched off', function () {
    $app = afsubElectronicBoot();
    $app['config']->set('cms.settings.aFinaSubscriptions.enabled', false);
    (new aFinaSubscriptionsServiceProvider($app))->boot();

    expect($app->make(ElectronicReasons::class)->of(afsubCartLine(['product_id' => 9, 'sku' => 'SUB-GOLD-MONTHLY'])))->toBeNull();
})->skip(fn () => !afsubElectronicKernel(), 'this aFina has no electronic delivery');

it('declares nothing with an aFina that has no electronic delivery', function () {
    (new aFinaSubscriptionsServiceProvider(afsubElectronicBoot()))->boot();

    expect(class_exists(ElectronicReasons::class))->toBeFalse();
})->skip(fn () => afsubElectronicKernel(), 'this aFina has electronic delivery');

it('accepts only true or false for the electronic key of a plan', function () {
    $plans = afsubConfig()['plans'];
    $plans['silver-monthly']['electronic'] = 'no';

    expect(afsubCatalog()->get('silver-monthly')->electronic)->toBeTrue()
        ->and(fn () => PlanCatalog::fromConfig(afsubConfig()['levels'], $plans))->toThrow(InvalidPlanConfig::class);
});

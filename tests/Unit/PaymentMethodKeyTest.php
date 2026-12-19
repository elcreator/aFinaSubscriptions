<?php

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrder;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Elcreator\aFinaSubscriptions\Settings;
use Seiger\sCommerce\Models\sOrder;

/** The method key a period order of the environment stores, with the given live connection in the config. */
function afsubMethodKey(string $environment, ?string $live): string
{
    require_once dirname(__DIR__) . '/Support/SCommerceStubs.php';
    sOrder::$missing = [];
    $app = afsubBoot();
    afsubOrdersTable();
    $live = $live === 'configured' ? afsubConnectionFor('live')->id() : $live;
    (new SCommercePeriodOrders($app->make(ConnectionRepository::class), new Settings(connections: ['live' => $live])))->create(new PeriodOrder('p', $environment,
        afsubConnectionFor($environment)->id(), 'in_1', 'u', '42', afsubCatalog()->get('silver-monthly'), 'create', null, null, 690, 'EUR'));

    return sOrder::query()->sole()->payment_info['method'];
}

it('stores the key under which aFina adds its payment method to sCommerce', function () {
    $key = afsubMethodKey('live', null);

    // PaymentMethodCatalog::add() stores the name and this identifier, which sCommerce joins.
    expect($key)->toStartWith(CheckoutPayments::NAME)
        ->and(CheckoutPayments::parse(substr($key, strlen(CheckoutPayments::NAME))))->toBe([afsubConnectionFor('live')->publicId(), 'card']);
});

it('names the live method of the same provider on a test order, which has none of its own', function () {
    expect(afsubMethodKey('test', 'configured'))->toBe('afina_' . afsubConnectionFor('live')->publicId() . '_card');
});

it('keeps the connection of a test order when no live one is configured or it is gone', function (?string $live) {
    expect(afsubMethodKey('test', $live))->toBe('afina_' . afsubConnectionFor('test')->publicId() . '_card');
})->with([null, '00000000-0000-4000-8000-000000000000']);

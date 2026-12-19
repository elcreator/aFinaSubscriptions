<?php

use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Orders\PeriodRecords;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Models\sOrder;
use Seiger\sCommerce\Services\OrderReferenceGenerator;
use Seiger\sCommerce\Services\OrderTaxes;

beforeEach(function () {
    require_once dirname(__DIR__) . '/Support/SCommerceStubs.php';
    $this->app = afsubBoot(['orders' => ['writer' => 'scommerce'], 'tax' => ['rate_bp' => 2300, 'code' => 'standard']]);
    $this->app->instance(OrderReferenceGenerator::class, new OrderReferenceGenerator());
    afsubOrdersTable();
    sOrder::$missing = [];
    OrderTaxes::$calls = [];
});

it('writes one sCommerce order per paid period that the ledger can settle and refund alone', function () {
    $uuid = afsubActive();
    $order = sOrder::query()->sole();
    $period = DB::table('afsub_periods')->first();
    $captured = afsubEvents('PaymentCaptured')[0];

    expect($period)->toMatchObject(['status' => 'allocated', 'order_source' => 'scommerce', 'order_type' => 'order', 'order_id' => (string) $order->id])
        ->and($captured->payload['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->id,
            'amount_minor' => 690])
        ->and($order->identifier)->toBe(SCommercePeriodOrders::identifier(afsubConnectionFor()->id(), 'in_1'))
        ->and($order->reference)->toBe('SUB-00001')
        ->and($order->payment_info)->toBe(['method' => 'afina_' . afsubConnectionFor('live')->publicId() . '_card'])
        ->and([(float) $order->cost, $order->currency, (int) $order->status, (int) $order->payment_status, (int) $order->user_id])->toBe([6.9, 'EUR', 1, 0, 42])
        ->and($order->products)->toHaveCount(1)
        ->and($order->products[0])->toMatchArray(['sku' => 'SUB-SILVER-MONTHLY', 'title' => 'Silver, monthly', 'quantity' => 1, 'price' => 6.9,
            'requires_shipping' => false, 'tracks_inventory' => false, 'period_start' => AFSUB_PERIOD_START, 'period_end' => AFSUB_PERIOD_END,
            'tax_rate' => 23, 'unit_price_net' => 5.61, 'tax_amount' => 1.29, 'tax_code' => 'standard', 'prices_include_tax' => true])
        ->and($order->totals)->toMatchArray(['subtotal_net' => 5.61, 'tax_total' => 1.29, 'grand_total' => 6.9])
        ->and($order->meta['integration'])->toBe(['environment' => 'test', 'actorId' => 0, 'source' => 'afinasubscriptions'])
        ->and($order->meta['afinasubscriptions'])->toMatchArray(['subscription_id' => $uuid, 'invoice_ref' => 'in_1', 'plan' => 'silver-monthly',
            'withdrawal' => ['mode' => 'service', 'accepted_at' => '2026-12-06T09:58:00.000Z', 'text_version' => '2026-12', 'period_days' => 14]])
        ->and(OrderTaxes::$calls)->toBe([[$order->identifier, 'afinasubscriptions']])
        ->and(DB::table('afsub_consents')->value('order_source'))->toBe('scommerce');
})->skip(PHP_VERSION_ID < 80400, 'sCommerce needs PHP 8.4');

it('finds the order of an invoice again instead of writing a second one', function () {
    afsubActive();
    $writer = $this->app->make(Elcreator\aFinaSubscriptions\Orders\PeriodOrders::class);
    $period = DB::table('afsub_periods')->first();
    $plan = $this->app->make(Elcreator\aFinaSubscriptions\Plans\PlanCatalog::class)->get('silver-monthly');
    $again = $writer->create(new Elcreator\aFinaSubscriptions\Orders\PeriodOrder($period->uuid, 'test', afsubConnectionFor()->id(), 'in_1', 'u', '42', $plan,
        'create', null, null, 690, 'EUR', null));

    expect($again->id)->toBe($period->order_id)->and(sOrder::query()->count())->toBe(1);
})->skip(PHP_VERSION_ID < 80400, 'sCommerce needs PHP 8.4');

it('refuses to write a test period into a shop that cannot mark it as test, and grants nothing', function () {
    sOrder::$missing = ['meta'];
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();

    expect(sOrder::query()->count())->toBe(0)
        ->and(DB::table('afsub_periods')->count())->toBe(0)
        ->and(afsubRow($uuid)->status)->toBe('incomplete')
        ->and(collect(afsubDeliveries())->firstWhere(0, 'SubscriptionInvoicePaid')[2])->toContain('SCOMMERCE_META_MISSING');
})->skip(PHP_VERSION_ID < 80400, 'sCommerce needs PHP 8.4');

it('chooses the order writer from config and fails closed when sCommerce is asked for but missing', function () {
    $writer = fn (string $choice) => aFinaSubscriptionsServiceProvider::orders(afsubBoot(['orders' => ['writer' => $choice]]));

    expect($writer('records'))->toBeInstanceOf(PeriodRecords::class);

    if (SCommercePeriodOrders::supported()) {
        expect($writer('scommerce'))->toBeInstanceOf(SCommercePeriodOrders::class)->and($writer('auto'))->toBeInstanceOf(SCommercePeriodOrders::class);
    } else {
        expect(afsubCaught(fn () => $writer('scommerce')->create(new Elcreator\aFinaSubscriptions\Orders\PeriodOrder('p', 'test', 'c', 'i', 'u', '42',
            afsubCatalog()->get('silver-monthly'), 'create', null, null, 690, 'EUR', null)))->getMessage())->toStartWith('ORDER_WRITER_UNAVAILABLE')
            ->and($writer('auto'))->toBeInstanceOf(PeriodRecords::class);
    }
});

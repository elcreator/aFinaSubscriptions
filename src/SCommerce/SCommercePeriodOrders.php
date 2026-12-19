<?php

namespace Elcreator\aFinaSubscriptions\SCommerce;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\SCommerce\ElectronicDelivery;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Events\Source;
use Elcreator\aFinaSubscriptions\Orders\OrderRef;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrder;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrders;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Tax\TaxSplit;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Models\sOrder;
use Seiger\sCommerce\Services\OrderReferenceGenerator;
use Seiger\sCommerce\Services\OrderTaxes;

/**
 * One sCommerce order per paid period, written through sCommerce's order model (aFina has no order-writing API):
 * one virtual line of the plan SKU with the period, the invoice amount and currency, the connection's environment
 * in `meta.integration` and the connection's aFina payment method, so aFina's ledger records the payment and the
 * order screen refunds that period alone. The payment status is left to that ledger. The order is written also without a
 * payer's address, because its money has arrived: aFina then asks a person for it.
 *
 * Loaded only behind the sCommerce capability check of the service provider. The order identifier is derived from
 * the connection and the invoice, so a repeat finds the order instead of writing a second one.
 */
final class SCommercePeriodOrders implements PeriodOrders
{
    public const SOURCE = 'scommerce';
    public const TYPE = 'order';
    /** Classes this writer needs; checked before it is chosen. */
    public const CLASSES = [sOrder::class, CheckoutPayments::class];

    public function __construct(private ConnectionRepository $connections, private Settings $settings, private ?LoggerInterface $logger = null)
    {
    }

    public static function supported(): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }

        foreach (self::CLASSES as $class) {
            if (!class_exists($class)) {
                return false;
            }
        }

        return true;
    }

    public static function identifier(string $connectionId, string $invoiceRef): string
    {
        return 'afsub-' . substr(hash('sha256', $connectionId . "\n" . $invoiceRef), 0, 40);
    }

    public function create(PeriodOrder $period): OrderRef
    {
        $identifier = self::identifier($period->connectionId, $period->invoiceRef);
        $existing = sOrder::query()->where('identifier', $identifier)->first();

        if ($existing !== null) {
            return new OrderRef(self::SOURCE, self::TYPE, (string) $existing->getKey());
        }

        $connection = $this->connections->get($period->connectionId);
        $exponent = CurrencyTable::exponent($period->currency) ?? throw new \RuntimeException('UNKNOWN_CURRENCY: ' . $period->currency);
        $major = static fn (int $minor): float => round($minor / (10 ** $exponent), $exponent);
        $amount = $major($period->amountMinor);

        $line = [
            'product_id' => $period->plan->productId,
            'line_key' => ElectronicPlans::LINE_PREFIX . $period->plan->code,
            'sku' => $period->plan->sku,
            'title' => $period->plan->title,
            'quantity' => 1,
            'price' => $amount,
            'priceNumber' => $amount,
            'priceAsFloat' => $amount,
            'sumAsFloat' => $amount,
            'requires_shipping' => false,
            'tracks_inventory' => false,
            'subscription_plan' => $period->plan->code,
            'period_start' => $period->periodStart,
            'period_end' => $period->periodEnd,
            'billing_reason' => $period->billingReason,
        ];
        $totals = [];
        // aFina before ElectronicDelivery: the order keeps its empty delivery, as before.
        $electronic = $period->plan->electronic && class_exists(ElectronicDelivery::class);

        if ($electronic) {
            $line[ElectronicDelivery::LINE_KEY] = ElectronicReason::SUBSCRIPTION;
        }

        if ($this->settings->taxRateBp !== null) {
            $split = TaxSplit::ofGross($period->amountMinor, $this->settings->taxRateBp);
            $line += [
                'tax_rate' => $this->settings->taxRateBp / 100,
                'unit_price_net' => $major($split->net),
                'unit_price_gross' => $amount,
                'tax_amount' => $major($split->tax),
                'prices_include_tax' => true,
            ] + ($this->settings->taxCode === null ? [] : ['tax_code' => $this->settings->taxCode]);
            $totals = ['subtotal_net' => $major($split->net), 'subtotal_gross' => $amount, 'tax_total' => $major($split->tax),
                'grand_total' => $amount, 'prices_include_tax' => true];
        }

        $address = $this->payerAddress($period);
        $order = new sOrder();

        if ($period->environment !== 'live' && !$order->hasOptionalColumn('meta')) {
            // A test period without its context would count as live in the shop: refuse instead.
            throw new \RuntimeException('SCOMMERCE_META_MISSING: run the sCommerce migrations so a test order keeps its environment.');
        }

        $meta = [
            'integration' => ['environment' => $period->environment, 'actorId' => 0, 'source' => Source::ID],
            Source::ID => array_filter([
                'subscription_id' => $period->subscriptionUuid,
                'invoice_ref' => $period->invoiceRef,
                'plan' => $period->plan->code,
                'period_start' => $period->periodStart,
                'period_end' => $period->periodEnd,
                'withdrawal' => $period->withdrawal,
            ], static fn ($v) => $v !== null),
        ];

        $order->forceFill([
            'identifier' => $identifier,
            'user_id' => (int) $period->localUserId,
            'user_info' => ['id' => (int) $period->localUserId] + ($address === null ? [] : ['address' => $address]),
            'delivery_info' => [],
            'payment_info' => ['method' => $this->methodKey($connection)],
            'products' => [$line],
            'cost' => $amount,
            'currency' => $period->currency,
            // As sCommerce's checkout does; the package does not know the buyer's language.
            'lang' => evo()->getLocale() ?: 'base',
            'status' => sOrder::ORDER_STATUS_NEW,
            'payment_status' => sOrder::PAYMENT_STATUS_PENDING,
            'history' => [['status' => sOrder::ORDER_STATUS_NEW, 'timestamp' => Carbon::now()->toDateTimeString(), 'user_id' => 0]],
        ]);

        if ($order->hasOptionalColumn('meta')) {
            $order->meta = $meta;
        }

        if ($totals !== [] && $order->hasOptionalColumn('totals')) {
            $order->totals = $totals;
        }

        if (class_exists(OrderTaxes::class)) {
            // The site's tax listeners may refine the lines; they never change the cost.
            OrderTaxes::apply($order, Source::ID);
        }

        if ($electronic) {
            $this->markElectronic($order);
        }

        $order->save();

        if (empty($order->reference) && class_exists(OrderReferenceGenerator::class)) {
            $reference = app(OrderReferenceGenerator::class)->generate((int) $order->getKey());

            if ($reference !== '') {
                $order->reference = $reference;
                $order->save();
            }
        }

        return new OrderRef(self::SOURCE, self::TYPE, (string) $order->getKey());
    }

    /**
     * The address of the subscription's first order that has a complete one, because it may have been corrected or
     * completed there, else the one given when the subscription was opened.
     *
     * @return array<string, string>|null
     */
    private function payerAddress(PeriodOrder $period): ?array
    {
        $ids = [];

        foreach (PayerAddresses::supported() ? $period->earlierOrders : [] as $ref) {
            if ($ref->source === self::SOURCE && $ref->type === self::TYPE) {
                $ids[] = $ref->id;
            }
        }

        foreach ($ids === [] ? [] : sOrder::query()->whereKey($ids)->orderBy('id')->get(['id', 'user_info']) as $order) {
            $address = PayerAddresses::completeOf(OrderMapper::json($order->getAttribute('user_info'))['address'] ?? null);

            if ($address !== null) {
                return $address;
            }
        }

        return $period->openingAddress;
    }

    /**
     * The checkout key of the aFina method: its name and identifier, as sCommerce stores and looks it up. aFina adds
     * methods for live connections only, and a test order names the live one of the same provider.
     */
    private function methodKey(Connection $connection): string
    {
        $live = $connection->environment() === 'live' ? null : $this->settings->connectionFor('live');

        if ($live !== null) {
            try {
                $named = $this->connections->get($live);
                $connection = $named->provider() === $connection->provider() ? $named : $connection;
            } catch (ConnectionException) {
                // The configured live connection is gone: the order keeps its own.
            }
        }

        return CheckoutPayments::NAME . CheckoutPayments::identifier($connection->publicId(), $this->settings->methodCode);
    }

    /** The order of a paid period matters more than its delivery method, so a failure never stops it. */
    private function markElectronic(sOrder $order): void
    {
        try {
            app(ElectronicDelivery::class)->applyTo($order);
        } catch (\Throwable $e) {
            $this->logger?->warning('aFinaSubscriptions could not mark a period order as delivered electronically.', [
                'identifier' => $order->identifier, 'exception' => $e::class]);
        }
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Orders;

use Elcreator\aFinaSubscriptions\Plans\Plan;

/**
 * One paid period to record as an order: the invoice money (minor units of the invoice currency), the plan
 * line, the subscriber, the consent to immediate access, if one was given, and where the payer's address may come from.
 *
 * @param array{accepted_at: string, text_version: string, period_days: int}|null $withdrawal
 * @param array<string, string>|null $openingAddress the address given when the subscription was opened (Addresses\PayerAddresses)
 * @param list<OrderRef> $earlierOrders the orders of the subscription's earlier periods, first one first
 */
final readonly class PeriodOrder
{
    public function __construct(
        public string $periodUuid,
        public string $environment,
        public string $connectionId,
        public string $invoiceRef,
        public string $subscriptionUuid,
        public string $localUserId,
        public Plan $plan,
        public string $billingReason,
        public ?string $periodStart,
        public ?string $periodEnd,
        public int $amountMinor,
        public string $currency,
        public ?array $withdrawal = null,
        public ?array $openingAddress = null,
        public array $earlierOrders = [],
    ) {
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Orders;

use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;

/** No shop: the period row of this package is the record, allocated as `subscriptions/subscription_period/<uuid>`. */
final class PeriodRecords implements PeriodOrders
{
    public function create(PeriodOrder $period): OrderRef
    {
        return new OrderRef(SubscriptionInvoices::COMMERCE_SOURCE, SubscriptionInvoices::PERIOD_TYPE, $period->periodUuid);
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Orders;

/**
 * Writes the order of a paid period. Called inside the transaction that records the period, so the order and the
 * period commit together; an implementation never opens a transaction on another connection. Idempotent per
 * period: called again for the same period it returns the same order.
 */
interface PeriodOrders
{
    public function create(PeriodOrder $period): OrderRef;
}

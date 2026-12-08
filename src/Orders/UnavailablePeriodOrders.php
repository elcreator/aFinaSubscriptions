<?php

namespace Elcreator\aFinaSubscriptions\Orders;

/** The configured order writer cannot run here (e.g. sCommerce asked for but not installed): nothing is written. */
final class UnavailablePeriodOrders implements PeriodOrders
{
    public function __construct(private string $writer)
    {
    }

    public function create(PeriodOrder $period): OrderRef
    {
        throw new \RuntimeException("ORDER_WRITER_UNAVAILABLE: the order writer {$this->writer} is not available on this site.");
    }
}

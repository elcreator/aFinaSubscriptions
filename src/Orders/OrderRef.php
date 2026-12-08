<?php

namespace Elcreator\aFinaSubscriptions\Orders;

/** The order a period is allocated to, as aFina allocations name it. */
final readonly class OrderRef
{
    public function __construct(public string $source, public string $type, public string $id)
    {
    }
}

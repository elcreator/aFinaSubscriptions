<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

/** A refund event arrived before the package recorded the kernel id of its own refund: delivered again later. */
final class RefundNotLinkedYet extends \RuntimeException
{
}

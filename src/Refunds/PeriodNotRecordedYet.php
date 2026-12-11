<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

/** A refund of a subscription payment arrived before the package recorded and linked its period: delivered again later. */
final class PeriodNotRecordedYet extends \RuntimeException
{
}

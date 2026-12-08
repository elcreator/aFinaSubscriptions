<?php

namespace Elcreator\aFinaSubscriptions\Support;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;

/** Carbon's clock, so a test clock set for the kernel applies here too. */
final class SystemClock implements Clock
{
    public function now(): string
    {
        return Timestamp::format(Carbon::now());
    }
}

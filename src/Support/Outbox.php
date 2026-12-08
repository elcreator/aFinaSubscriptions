<?php

namespace Elcreator\aFinaSubscriptions\Support;

use Elcreator\aFina\Events\EventPublisher;
use Illuminate\Support\Facades\DB;

/** State and its events commit together only when the outbox writes on this package's database connection. */
final class Outbox
{
    public static function assertJoins(EventPublisher $publisher): void
    {
        if (method_exists($publisher, 'joins') && !$publisher->joins(DB::connection())) {
            throw new \RuntimeException('OUTBOX_CONNECTION: the aFina outbox writes on another database connection; subscription state and its events could commit apart.');
        }
    }
}

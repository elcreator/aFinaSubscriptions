<?php

namespace Elcreator\aFinaSubscriptions\Console;

use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Ticker;
use Illuminate\Console\Command;

/** Lets subscription deadlines pass and reconciles with the provider; never charges. Scheduled every minute. */
class TickCommand extends Command
{
    public const NAME = 'afsub:tick';

    protected $signature = 'afsub:tick {--limit=100 : at most this many rows per step}';

    protected $description = 'Apply grace and period ends, reconcile scheduled price changes and settle waiting subscription periods.';

    public function handle(Ticker $ticker, Settings $settings): int
    {
        if (!$settings->enabled) {
            $this->info('[afsub:tick] aFinaSubscriptions is disabled.');

            return self::SUCCESS;
        }

        $counts = $ticker->run(max(1, min(1000, (int) $this->option('limit'))));
        $this->info('[afsub:tick] ' . implode(', ', array_map(static fn ($k, $v) => "$k $v", array_keys($counts), $counts)) . '.');

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Console;

use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Withdrawal\Holidays;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalReview;
use Illuminate\Console\Command;

/** Shows what a person has to check about withdrawal periods. Refunds and changes no subscription. */
class WithdrawalsCommand extends Command
{
    protected $signature = 'afsub:withdrawals {--environment= : only live or test}';

    protected $description = 'List missing public holiday lists and withdrawals that may have been refused too early. Refunds nothing.';

    public function handle(WithdrawalReview $review, Holidays $holidays, Clock $clock): int
    {
        $environment = in_array($this->option('environment'), ['live', 'test'], true) ? $this->option('environment') : null;
        $gaps = $review->holidays($environment);
        $year = (int) substr($clock->now(), 0, 4);

        if ($gaps !== null) {
            $this->line('Seller country: ' . ($gaps['seller_country'] ?? 'NOT SET (config withdrawal.seller_country)'));
            $this->line('Countries without a holiday list: ' . ($gaps['missing_lists'] === [] ? 'none' : implode(', ', $gaps['missing_lists']) . ' (config withdrawal.holidays)'));
            $this->line('Recent buyers without a known country: ' . $gaps['unknown_buyers']);

            if ($gaps['invalid'] !== []) {
                $this->line('Config withdrawal.holidays entries ignored: ' . implode(', ', $gaps['invalid']));
            }
        }

        foreach (array_unique(array_filter([$holidays->seller, 'SK', 'CZ'])) as $country) {
            foreach ([$year, $year + 1] as $listed) {
                $days = $holidays->of($country, $listed);
                $this->line("{$country} {$listed}: " . ($days === [] ? 'no list' : implode(', ', array_map(
                    static fn (string $day, bool $unverified): string => $day . ($unverified ? ' (unverified)' : ''), array_keys($days), $days))));
            }
        }

        $rows = $review->refused($environment);
        $this->line('Withdrawals to check: ' . count($rows));

        foreach ($rows as $row) {
            $this->line("- {$row['subscription_id']} user {$row['user_id']}: {$row['why']}" . ($row['at'] === null ? '' : " at {$row['at']}")
                . ", counted before to {$row['counted_before']}, open to {$row['closes_at']} ({$row['zone']})");
        }

        return self::SUCCESS;
    }
}

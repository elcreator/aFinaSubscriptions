<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

/**
 * Public holidays that extend a withdrawal period (LB-EU-REG-1182-3-4): built in for Slovakia (LB-SK-HOLIDAYS) and
 * Czechia (LB-CZ-HOLIDAYS), checked for 2026 and 2027, plus the days of config `withdrawal.holidays`, which only add.
 * A day whose status is disputed counts, as it can only make the period longer; it is marked unverified.
 */
final class Holidays
{
    /** Per country, a day as in the config => the years it is unverified in: [first, last], null for none. */
    private const BUILT_IN = [
        'SK' => [
            '01-01' => null,
            '01-06' => null,
            'easter-2' => null,
            'easter+1' => null,
            '05-01' => null,
            // § 4b: still a holiday in 2026, but no day of rest.
            '05-08' => [2026, 2026],
            '07-05' => null,
            '08-29' => null,
            // § 2 ods. 3: state holidays that are no days of rest.
            '09-01' => [2024, null],
            '10-28' => [2021, null],
            '11-17' => [2025, null],
            // § 4b as for 8 May; the Official Journal lists it for 2026 all the same.
            '09-15' => [2026, 2026],
            '11-01' => null,
            '12-24' => null,
            '12-25' => null,
            '12-26' => null,
        ],
        'CZ' => [
            '01-01' => null,
            'easter-2' => null,
            'easter+1' => null,
            '05-01' => null,
            '05-08' => null,
            '07-05' => null,
            '07-06' => null,
            '09-28' => null,
            '10-28' => null,
            '11-17' => null,
            '12-24' => null,
            '12-25' => null,
            '12-26' => null,
        ],
    ];

    /** The last year the built-in lists were checked for: later they still extend a period, but count as missing. */
    public const CHECKED_UNTIL = 2027;

    /** @var array<string, list<string>> */
    private array $extra = [];
    /** @var list<string> config entries that name no country or no day */
    private array $invalid = [];

    /**
     * @param string|null $seller the seller's country, ISO 3166-1 alpha-2; null while the site has not set it
     * @param array<array-key, mixed> $extra country => days: `MM-DD`, `YYYY-MM-DD` or `easter+N` / `easter-N`
     */
    public function __construct(public readonly ?string $seller = null, array $extra = [])
    {
        foreach ($extra as $country => $days) {
            $code = strtoupper(trim((string) $country));

            if (preg_match('/^[A-Z]{2}$/D', $code) !== 1 || !is_array($days)) {
                $this->invalid[] = (string) $country;

                continue;
            }

            foreach ($days as $day) {
                $day = is_string($day) ? strtolower(trim($day)) : '';

                if (self::isDay($day)) {
                    $this->extra[$code][] = $day;
                } else {
                    $this->invalid[] = $code . ($day === '' ? '' : ' ' . $day);
                }
            }
        }
    }

    /** @return list<string> */
    public function invalid(): array
    {
        return $this->invalid;
    }

    /** @return list<string> every country with days: the seller's and those of the config first, then the built-in ones */
    public function countries(): array
    {
        return array_values(array_unique(array_filter([$this->seller, ...array_keys($this->extra), ...array_keys(self::BUILT_IN)])));
    }

    /** Whether the country has a list for the year: single dates of another year are none, nor is a built-in one not checked for it. */
    public function knows(string $country, int $year): bool
    {
        return isset(self::BUILT_IN[$country]) ? $year <= self::CHECKED_UNTIL : $this->of($country, $year) !== [];
    }

    /** @return array<string, bool> the country's holidays of a year by date, true where unverified */
    public function of(string $country, int $year): array
    {
        $days = [];

        foreach (self::BUILT_IN[$country] ?? [] as $day => $doubt) {
            $days[self::dateOf($day, $year)] = $doubt !== null && $year >= $doubt[0] && $year <= ($doubt[1] ?? $year);
        }

        foreach ($this->extra[$country] ?? [] as $day) {
            $date = self::dateOf($day, $year);

            if ($date !== null) {
                $days[$date] = false;
            }
        }

        ksort($days);

        return $days;
    }

    /**
     * The day itself, or the next one that is no Saturday, Sunday or public holiday in any of the countries.
     *
     * @param list<string> $countries
     */
    public function workingDay(string $day, array $countries): string
    {
        $date = new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone('UTC'));

        // Bounded: a config that lists every day must not hang the page.
        for ($i = 0; $i < 366; $i++, $date = $date->modify('+1 day')) {
            $holiday = array_filter($countries, fn (string $country): bool => isset($this->of($country, (int) $date->format('Y'))[$date->format('Y-m-d')]));

            if ((int) $date->format('N') < 6 && $holiday === []) {
                break;
            }
        }

        return $date->format('Y-m-d');
    }

    private static function isDay(string $day): bool
    {
        return preg_match('/^easter[+-]\d{1,2}$/D', $day) === 1
            || (preg_match('/^(?:(\d{4})-)?(\d{2})-(\d{2})$/D', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], $m[1] === '' ? 2028 : (int) $m[1]));
    }

    /** The date of a listed day in a year, null when it has none then. */
    private static function dateOf(string $day, int $year): ?string
    {
        if (str_starts_with($day, 'easter')) {
            return self::easter($year)->modify(substr($day, 6) . ' days')->format('Y-m-d');
        }

        if (strlen($day) === 10) {
            return str_starts_with($day, $year . '-') ? $day : null;
        }

        return checkdate((int) substr($day, 0, 2), (int) substr($day, 3), $year) ? sprintf('%04d-%s', $year, $day) : null;
    }

    /** Easter Sunday of the Gregorian calendar (Meeus/Jones/Butcher); ext-calendar is not required. */
    private static function easter(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, intdiv($n, 31), $n % 31 + 1), new \DateTimeZone('UTC'));
    }
}

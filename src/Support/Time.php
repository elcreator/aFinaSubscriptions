<?php

namespace Elcreator\aFinaSubscriptions\Support;

use Elcreator\aFina\Events\Timestamp;

/** RFC 3339 UTC times with milliseconds, the only form this package stores; they compare as text. */
final class Time
{
    public static function valid(mixed $value): bool
    {
        return is_string($value) && Timestamp::parse($value) !== null;
    }

    /** The time, or null when it is not in the canonical form. */
    public static function canonical(mixed $value): ?string
    {
        return self::valid($value) ? $value : null;
    }

    public static function addDays(string $time, int $days): string
    {
        $parsed = Timestamp::parse($time) ?? throw new \InvalidArgumentException('Not an RFC 3339 UTC time with milliseconds.');

        return Timestamp::format($parsed->modify(($days >= 0 ? '+' : '') . $days . ' days'));
    }

    public static function addYears(string $time, int $years): string
    {
        $parsed = Timestamp::parse($time) ?? throw new \InvalidArgumentException('Not an RFC 3339 UTC time with milliseconds.');

        return Timestamp::format($parsed->modify(($years >= 0 ? '+' : '') . $years . ' years'));
    }

    /** Whole seconds from $from to $to (negative when $to is earlier). */
    public static function seconds(string $from, string $to): int
    {
        $a = Timestamp::parse($from) ?? throw new \InvalidArgumentException('Not an RFC 3339 UTC time with milliseconds.');
        $b = Timestamp::parse($to) ?? throw new \InvalidArgumentException('Not an RFC 3339 UTC time with milliseconds.');

        return $b->getTimestamp() - $a->getTimestamp();
    }

    public static function addMinutes(string $time, int $minutes): string
    {
        $parsed = Timestamp::parse($time) ?? throw new \InvalidArgumentException('Not an RFC 3339 UTC time with milliseconds.');

        return Timestamp::format($parsed->modify(($minutes >= 0 ? '+' : '') . $minutes . ' minutes'));
    }

    /** The earlier of two times; null counts as unknown and loses. */
    public static function earliest(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return strcmp($a, $b) <= 0 ? $a : $b;
    }
}

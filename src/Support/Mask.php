<?php

namespace Elcreator\aFinaSubscriptions\Support;

/** Personal data as screens and agents see it: enough to tell members apart, not enough to write to them. */
final class Mask
{
    /** `jane.doe@example.com` → `j***@e***.com`; null stays null. */
    public static function email(?string $email): ?string
    {
        if ($email === null || !str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $dot = strrpos($domain, '.');
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1) . '***@' . mb_substr($domain, 0, 1) . '***' . $tld;
    }
}

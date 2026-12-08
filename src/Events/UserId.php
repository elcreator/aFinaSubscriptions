<?php

namespace Elcreator\aFinaSubscriptions\Events;

/** The web user id as the event contracts carry it (`local_user_id`): a positive number of at most MAX_DIGITS digits. */
final class UserId
{
    public const MAX_DIGITS = 10;

    public static function valid(mixed $id): bool
    {
        return is_string($id) && ctype_digit($id) && (int) $id > 0 && strlen($id) <= self::MAX_DIGITS;
    }
}

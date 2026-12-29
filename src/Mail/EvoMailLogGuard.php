<?php

namespace Elcreator\aFinaSubscriptions\Mail;

use EvolutionCMS\Mail;

/**
 * An accepted mail of this package goes out without an entry in the EVO Event Log, by the flag Mail itself uses against
 * recursion. Never instantiated.
 */
final class EvoMailLogGuard extends Mail
{
    /**
     * @template T
     * @param callable(): T $send
     * @return T
     */
    public static function quietly(callable $send): mixed
    {
        $previous = self::$loggingMailSentEvent;
        self::$loggingMailSentEvent = true;

        try {
            return $send();
        } finally {
            self::$loggingMailSentEvent = $previous;
        }
    }

    /** Whether a mail sent now would be logged; for tests. */
    public static function logging(): bool
    {
        return !self::$loggingMailSentEvent;
    }
}

<?php

namespace Elcreator\aFinaSubscriptions\Mail;

use EvolutionCMS\Mail;

/**
 * Evolution CMS 3.5.8+ writes every accepted mail, its text and addresses, to the manager's Event Log. A mail of this
 * package goes out with that entry suppressed, by the flag Mail itself uses against recursion. EVO still logs a mail the
 * mail server refused. Never instantiated.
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

<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/**
 * Sends one mail, given as plain text. Throws when it was not handed over: a mail counts as sent only after send() returned.
 * A site that binds its own gets every mail of the package; aFina then neither sends nor records them.
 */
interface Mailer
{
    /** @throws MailNotSent */
    public function send(string $to, string $subject, string $body): void;
}

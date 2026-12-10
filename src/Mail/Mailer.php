<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/** Sends one plain-text mail. Throws when it was not handed over: a mail counts as sent only after send() returned. */
interface Mailer
{
    /** @throws MailNotSent */
    public function send(string $to, string $subject, string $body): void;
}

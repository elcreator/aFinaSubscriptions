<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/** A mail was not handed over; $reason is a short code, never an address. */
final class MailNotSent extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Mail not sent: ' . $reason . '.');
    }
}

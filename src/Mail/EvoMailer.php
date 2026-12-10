<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/** The site's own mail settings, through `evo()->sendmail()`, which answers false instead of throwing. */
final class EvoMailer implements Mailer
{
    public function send(string $to, string $subject, string $body): void
    {
        try {
            $sent = evo()->sendmail(['to' => $to, 'subject' => $subject, 'body' => $body, 'type' => 'text']);
        } catch (\Throwable $e) {
            throw new MailNotSent(substr(strrchr('\\' . $e::class, '\\') ?: 'exception', 1));
        }

        if ($sent !== true) {
            throw new MailNotSent('sendmail_failed');
        }
    }
}

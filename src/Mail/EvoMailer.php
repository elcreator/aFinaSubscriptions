<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/**
 * The site's own mail settings, through `evo()->sendmail()`, which answers false instead of throwing. Takes the plain text,
 * like every Mailer, and sends it as HTML. With an aFina that has PackageMails, Mails sends through that instead.
 */
final class EvoMailer implements Mailer
{
    public function send(string $to, string $subject, string $body): void
    {
        try {
            $html = MailHtml::of($body);
            $sent = EvoMailLogGuard::quietly(static fn () => evo()->sendmail(['to' => $to, 'subject' => $subject, 'body' => $html]));
        } catch (\Throwable $e) {
            throw new MailNotSent(substr(strrchr('\\' . $e::class, '\\') ?: 'exception', 1));
        }

        if ($sent !== true) {
            throw new MailNotSent('sendmail_failed');
        }
    }
}

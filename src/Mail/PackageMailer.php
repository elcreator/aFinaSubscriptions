<?php

namespace Elcreator\aFinaSubscriptions\Mail;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\PackageMail;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;

/** Sends a mail through aFina, which records the attempt on its E-mail tab. Used only with an aFina that has PackageMails. */
final class PackageMailer
{
    public function __construct(private PackageMails $mails)
    {
    }

    /**
     * @param int $id the row in afsub_mails, by which the attempt is found
     * @param array{source: string, type: string, id: string}|null $order the order the mail is about, when it is known for sure
     * @throws MailNotSent also when the answer of the mail server got lost: such a mail is tried again (it may arrive twice)
     */
    public function send(string $kind, int $id, string $environment, #[\SensitiveParameter] string $to, string $subject, #[\SensitiveParameter] string $body, ?array $order = null): void
    {
        $outcome = $this->mails->send(new PackageMail(
            package: aFinaSubscriptionsServiceProvider::NAME,
            kind: $kind,
            audience: in_array($kind, Mails::OPERATOR, true) ? PackageMail::OPERATOR : PackageMail::MEMBER,
            environment: $environment,
            recipient: $to,
            subject: $subject,
            html: MailHtml::of($body),
            order: self::order($environment, $order),
            reference: (string) $id,
        ));

        if ($outcome->status !== BuyerMail::SENT) {
            throw new MailNotSent($outcome->code !== '' ? $outcome->code : $outcome->status);
        }
    }

    /** @param array{source: string, type: string, id: string}|null $order */
    private static function order(string $environment, ?array $order): ?OrderIdentity
    {
        try {
            return $order === null ? null : new OrderIdentity($environment, $order['source'], $order['id'], $order['type']);
        } catch (\InvalidArgumentException) {
            return null; // Only the log would show it: no reason to hold back a mail.
        }
    }
}

# Manager module, refunds and mails

The module **Subscriptions** (under Modules) has four views:

- **Plans:** each plan's level, interval, price, SKU, provider price id per environment (the aFina mapping `plan_price`, else `price_refs`), allowances and how many subscriptions give access through it.
- **Subscribers:** linked subscriptions, newest first, filtered by status or user id: plan, status, period end, grace end and access end. A member appears by user id and a masked e-mail.
- **Reasons to review:** staff free-text reasons that a data subject erasure marked for review, with the reason text and a button that clears it (needs `subscriptions_manage`; see [Data subjects](privacy.md)).
- **Member:** one subscription: its state, the withdrawal window, its paid periods with their orders and refunds (aFina's and the provider's own), the credits decisions after refunds, the mails sent, and the history: checkout, paid periods, status and plan changes, failed attempts, refunds and the end of access.

Every view except Member shows a warning while subscriptions may be opened without the payer's address ([The payer's address](commands.md#the-payers-address)).

### Permissions

| key | gives |
|---|---|
| `subscriptions_view` | the module |
| `subscriptions_manage` | clearing a free-text reason marked for review after a data subject erasure |
| `subscriptions_refund` | the refund and withdrawal forms; aFina's `afina_refund` is needed as well, and the forms are shown only with both |

A migration registers the keys, gives the Administrator role all three, and adds the role **Membership manager**: `subscriptions_view`, aFina's `afina_view` (aFina's Payments and Deliveries), `exec_module` and the manager basics, and no refund key. aFina's `afina_refund` is never granted by this package: the site owner grants it.

### Refunds

`Elcreator\aFinaSubscriptions\Refunds\Refunds`, used by the module and the MCP tool. Money goes back only through aFina's `PaymentRefunder`, which calls the provider's `Refundable`. A renewal paid only by notification is refundable once its period is allocated.

- **Refund last invoice and end now** (`endNow($subscriptionId, $reason)`): refunds the last accepted period with a charge, then ends access at once and asks the provider to cancel now. Earlier periods keep their money. The reason is required and kept with the refund.
- **Withdrawal** (`withdraw($subscriptionId, $withdrawnAt, $reason)`), in `service` mode only: the consumer withdrew at `$withdrawnAt` (not later than now) within the window. It refunds what `WithdrawalWindow::proRata()` leaves of the first period (LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5, LB-CJEU-C-641-19), then ends access and asks the provider to cancel. Outside the window it is refused with `withdrawal_closed`, in `content` mode with `withdrawal_waived`.

Never twice:

- There is one package refund per period (`afsub_refunds`). Its amount and kernel key are stored before aFina is asked, so a crash or a second click asks again with the same key and amount, and aFina returns the same refund.
- The amount is what is due (the period, or the withdrawal's pro-rata rest) less what was refunded of the payment already. A refund made in the provider's dashboard counts, so only the difference is refunded, or nothing (`covered`) when earlier refunds reach what is due.
- Both `subscriptions_refund` and `afina_refund` are checked before anything, also when nothing would be sent to aFina (covered, or a repeat of a confirmed refund): those still end access and billing. A refusal by aFina before anything was reserved changes nothing and may be retried. A refund the provider failed keeps access; a retry gets a new key.

Access ends once aFina holds the refund (requested, pending, unknown or confirmed). The subscription is then `ended` for good (`revoked_at`): no later provider state or payment gives access or an allowance again. The provider cancel is a manager's explicit action; the package never cancels on its own. It only completes a cancel that a manager's refund started (below).

Outcomes that come later are followed up:

- A provider cancel answered `pending` (or not answered) is settled by the next subscription state: `canceled` confirms it; `active` or `past_due` observed after the request fails it. A repeat of the action reads the provider subscription once; there is no polling. Health counts pending (`cancel_pending`) and failed (`cancel_failed`) cancels.
- A refund aFina reports as failed after it ended access leaves the member with neither access nor money: health counts it (`failed`) and the member page shows it.
- If the process stops after a refund ended access but before the provider cancel was asked, health counts it (`cancel_unrequested`) and the member page shows it. The next tick asks that cancel once, with a key never sent before; it never asks the refund again. A cancel answered rejected or failed then waits for a Retry; the tick does not ask it again.
- A cancel left to a sibling refund row (`not_needed`) whose own cancel then failed shows on the member page as not covered any more.
- All four have a Retry button on the member page (both refund permissions), and the MCP tool `subscriptions.retry`. It asks again for that period only: a failed refund with a new key and the amount due less what was refunded of the payment since, a failed, unasked or no longer covered cancel with a new key. A confirmed refund or cancel is not asked again.
- The operator gets one mail for each failed refund attempt (after access ended) and each failed cancel attempt, with a link to the member page (see Mails).
- An answer is recorded only for the attempt (key) that asked and under the claim it made, so a slow answer never overwrites a newer attempt, nor the answer of a tick that reclaimed a stale cancel with the same key.
- A refund whose kernel record cannot be read is skipped by the tick's scan and counted (`refund_lookups_failed`, with a log warning on every tick); the other refunds are still recorded.
- A provider cancel the tick cannot resume because its row throws is skipped and counted (`cancel_resumes_failed`, with a log warning); the other cancels are still resumed, and the next tick asks it again.

**Credits after a refund.** A refund of a period that granted an allowance may take some of it back (`AllowanceRevoked`). The package proposes floor(quantity × the share of the period's price refunded so far), less what earlier refunds of it took or propose, so rounding favours the customer; a manager decides the number.

- The refund forms (and `subscriptions.refund`'s `revoke`) take credits per allowance kind, applied once aFina confirms the refund (`PaymentRefunded`). End-now is prefilled with the proposal; a kind left empty takes the proposal; all empty means decide later.
- A refund made anywhere else (the provider's dashboard, matched by its `invoice_ref`, or an approved refund request) takes nothing back on its own: the member page shows it as waiting for a credits decision with the proposal, to confirm or change (`subscriptions.revoke`). Health counts them (`awaiting_credit_decisions`).
- A decision of 0 is recorded and publishes nothing. A decision is at most what is left of the allowance after earlier decisions; the consumer takes back at most what is still unused.

Known limits (fail-closed on purpose):
- A refund row whose cancel was left to a sibling row (`not_needed`) is asked again only by its Retry once that sibling's cancel failed (the member page offers it). The tick does not ask it on its own: its key carries this row's uuid and attempt, never the sibling's, so the tick would send a second, separate cancel without a manager, as it does not ask the failed sibling either. The failed sibling is what health and the operator mail report.

## Mails

The package mails members with the site's mail settings, to the e-mail of the web user. Each mail goes out once per subscription and occasion (`afsub_mails`):

| mail | when | once per |
|---|---|---|
| dunning | a renewal failed: on each day of `mails.dunning_days` (0 and 3) from the first failed attempt, while the subscription is past due or in grace; after missed ticks or a mailer outage only the latest due day | failure series and day |
| cancel | the provider confirmed a cancel at the period end | cancellation (a cancel after a resume is confirmed again) |
| consent | the confirmation of the withdrawal consent on a durable medium (LB-SK-CONSUMER-17-12-B) | subscription |
| refunded | a refund this package sent was confirmed: the amount, full or partial, when the bank usually credits it (aFina `finance.refund_bank_days`, worded by aFina's `refund_bank_delay`), that access ended and the credits taken back. Not for a refund made in the provider's dashboard or of a request | aFina refund |
| refund_decided | a refund request of this package was decided: approved with the amount and the bank delay (none when the provider refused the refund), or rejected with the manager's reason | request |
| refund_failed (operator) | a refund failed after it ended access: the member has neither access nor money | refund attempt |
| cancel_failed (operator) | the provider did not take a cancel after a refund (rejected, error, unknown, or still billing) | cancel attempt |

The two operator mails go to `mails.operator_email`, else the site's sender address (`emailsender`), never to the member. They carry the subscription id, the failure code and a link to the member page (`mails.manager_url`; set it, because the tick runs from cron, where the site's own manager URL may name `localhost`), and no personal data. One whose attempt was settled before it went out (a Retry went through) is skipped.

- A mail counts as sent only after the mailer returned. A failure keeps it pending, with the error code and a back-off. So does a lost answer of the mail server (`SMTP_NO_ANSWER`): the mail is sent again, and in a rare case arrives twice.
- See [How mails are sent](#how-mails-are-sent) for the sender and the format.
- A mail whose occasion passed before it went out (the member paid, the cancel was taken back) is skipped.
- The consent confirmation is the package's own listener of `aFinaSubscriptions.ConsentRecorded`. It waits until the consent is linked to the order of the initial period, so it never goes out without that order. When the mail fails, the listener throws, so the outbox keeps the confirmation pending and retries it.
- `mails.enabled = false` turns all of them off, the operator mails included; a site that sends the confirmation itself then listens to the event. `mails.member = false` turns off only the mails to members, `mails.operator = false` only the operator alerts.

### How mails are sent

The first that applies:

1. **A mailer of the site.** A site that binds its own `Elcreator\aFinaSubscriptions\Mail\Mailer` in the container gets every mail as plain text: `send($to, $subject, $body)`. aFina neither sends nor records it.
2. **Through aFina**, when it has `BuyerMail\PackageMails` (later than 0.1.92). Each attempt is listed on aFina's E-mail tab with a masked address and the number of the row in `afsub_mails`, never with the text; the two operator mails are marked as such. The consent confirmation also names its order. aFina holds no mail back: when and how often is decided here. A mailer class the site put in place of EVO's own (`MODxMailer`) is not used; bind the package's `Mailer` instead.
3. **`evo()->sendmail()`**, with an older aFina. An accepted mail is kept out of the EVO Event Log. EVO still logs a mail that could not be sent, with its text and address.

In 2 and 3 the mail is HTML made from the language lines `mail_*`, which stay plain text: everything is escaped, an empty line starts a paragraph and an http(s) address becomes a link. Through aFina it has a plain-text part too.

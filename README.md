# aFinaSubscriptions

Subscriptions for Evolution CMS 3.5 on the aFina kernel. The site lists its plans and membership levels in config. Payment providers are reached only through aFina's recurring payments API (K48). The package then:

- keeps the state of each subscription;
- writes one order for every paid billing period;
- publishes the member's level, and the allowances of each period, for other packages;
- shows plans, subscribers and each member's history in a manager module, refunds a period through aFina, and mails members about failed payments, cancellations and their withdrawal consent;
- offers subscriptions to AI agents through eMCP.

The package never charges anyone itself. It publishes a level; deciding what that level unlocks is up to the consuming package.

## Requirements

- PHP 8.3 or newer, Evolution CMS 3.5.9 or newer, and the aFina kernel with K48 (`RecurringPayments`, `SubscriptionInvoices`, the subscription event contract).
- An aFina payment connection whose provider implements `RecurringProvider`.
- Optional: sCommerce (PHP 8.4) for the period orders. Without it, the periods are kept in this package's own table and allocated under `commerce_source = subscriptions`.

## Configuration

Put the settings under `cms.settings.aFinaSubscriptions`; `config/aFinaSubscriptions.php` documents every key. The package has no built-in levels, plans, VAT rate or provider.

```php
'levels' => ['silver', 'gold'],              // lowest first
'plans' => [
    'silver-monthly' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 690, 'currency' => 'EUR',
        'sku' => 'SUB-SILVER-MONTHLY', 'price_refs' => ['live' => '...', 'test' => '...'], 'allowances' => ['downloads' => 1]],
    'gold-monthly' => ['level' => 'gold', 'interval' => 'month', 'amount_minor' => 1490, 'currency' => 'EUR', 'sku' => 'SUB-GOLD-MONTHLY',
        'price_refs' => ['live' => '...', 'test' => '...']],
],
'connections' => ['live' => '<aFina connection id>', 'test' => '<aFina connection id>'],
'tax' => ['rate_bp' => 2300],                 // e.g. 23 % (LB-SK-VAT-27-1); prices include it
'withdrawal' => ['period_days' => 14, 'text_version' => '2026-12'],  // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
```

Each plan's provider price is looked up in two places, in this order:

1. the aFina mapping `plan_price` for that connection, with the plan code as the key;
2. `price_refs[environment]` in the plan's config.

An incoming price is matched back to its plan the same way. If no plan has that price, or two plans do, nothing is granted: the subscription is flagged `unknown_price` for attention.

An invalid plan config makes the consumer fail permanently with `CONFIG_INVALID`, listing every problem at once.

## Commands

Use `Elcreator\aFinaSubscriptions\Subscriptions\Subscriptions` from the container:

| Method | Does |
|---|---|
| `checkout($userId, $plan, $environment, WithdrawalConsent $consent, $successUrl, $cancelUrl, $intentKey)` | Opens the provider's checkout and returns `subscriptionId` and `redirectUrl`. The same intent key returns the same checkout while it is open. Once that checkout expired or the provider concluded it, the intent is spent: the same key passes the checks below again and, if allowed, opens a new checkout with a new provider key. A member has at most one open checkout per environment: another form for the same plan gets the same provider session, and one for another plan is refused with `checkout_open`. A checkout stays open until the provider links its subscription or it expires: at the later of `checkout.ttl_minutes` and the provider session's own expiry, when the provider reports one, because the kernel cannot expire a session early. A member whose earlier subscription ended here but can still be billed by the provider (provider status active, past_due or incomplete, and no cancel at a period end that has passed) is refused with `billing_active`, so the page can offer to pay the open invoice or update the payment method instead. `$userId` must be a valid `local_user_id` of the event contracts (`Events\UserId`: at most 10 digits), else `invalid_user`. |
| `changePlan($subscriptionId, $plan, $actorId)` | **Upgrade** (a higher level, a longer interval, or a dearer plan): applied now, with the provider's proration. With `upgrade.grant_on = paid` (the default) the higher level is given only once the prorated invoice is settled. A provider that can (aFina `ChangesPriceWhenPaid`, e.g. Stripe `pending_if_incomplete`) is asked to move the price only once that invoice is paid: until then the old plan bills, the member's `pending_upgrade` shows the plan waiting, another upgrade is refused (`upgrade_pending`), and a failed top-up keeps the old plan without a grace window or dunning. `immediate` gives the level as soon as the provider reports the new price. **Downgrade**: scheduled at the provider for the period end; the lower level applies as soon as the provider reports it. Choosing the current plan drops a scheduled change. |
| `cancel($subscriptionId, $atPeriodEnd, $actorId)`, `resume($subscriptionId, $actorId)` | Cancels, or takes back a cancellation at the period end. A subscription that ended here but can still be billed by the provider (the `billing_active` rule above) can be canceled now, or at its period end while the provider reports it active, so the member can stop that billing and start a new subscription. |
| `forUser($environment, $userId)` | Lists the user's subscriptions, without any provider references. |

A refusal throws `SubscriptionRefused`. Its `refusal` code is stable and safe to show, and `messageKey()` gives the matching `lang/en` message. Every mutation goes through the kernel's idempotent operation runner, keyed by subscription, revision and target, so a double click charges once.

### Withdrawal

The legal basis of every rule here is in [docs/legal-basis.md](docs/legal-basis.md). Defaults the owner still has to confirm are listed there as owner questions.

`withdrawal.subscription_mode` chooses the rules a subscription follows:

- **`service` (default).** A membership is treated as a digital service (LB-CJEU-C-234-25, LB-EU-COM-2021-GUIDANCE).
  - The checkout box (lang `withdrawal_text_service`) asks for access to start at once.
  - The consumer may still withdraw within `withdrawal.period_days` of concluding the contract. They then pay for the part already provided (LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5) and lose the right only after full performance (LB-EU-CRD-16-A, LB-SK-CONSUMER-19-1-A).
- **`content`.** The box (lang `withdrawal_text_content`) waives the right once access starts (LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M). Use it only for offers of stable, specified content.

One-off packs are digital content and keep the content waiver. They are sold by aPaywall, not by this package.

A checkout needs a `WithdrawalConsent` (LB-SK-CONSUMER-17-10) that is:

- accepted;
- for the `text_version` currently configured;
- given at a plausible time: not more than 5 minutes in the future, and not older than 24 hours.

The package stores the mode, the consent time, the text version, the withdrawal period and the plan with the subscription. The consent is linked to the order of the initial (`create`) period, also when a renewal is settled before it.

**Window and amount.** `Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow` answers two questions:

- `state($subscriptionId)`: whether the window is open. It runs from the conclusion of the contract, that is the first paid period. Renewals and plan changes open no new window (LB-CJEU-C-565-22). In `content` mode it is never open. A time before the conclusion is not in the window (`before_conclusion`).
- `proRata($subscriptionId, $withdrawnAt)`: what the consumer owes for the first period, pro rata temporis (LB-CJEU-C-641-19), and what to refund. It returns null whenever the window is not open at `$withdrawnAt`, including before the conclusion.

A manager carries out a declared withdrawal with its pro-rata refund (see [Refunds](#refunds)). The consumer's withdrawal function of the online interface (LB-SK-CONSUMER-20A) is the site's: it calls `Refunds::requestWithdrawal($subscriptionId, $userId)` for the signed-in member. That files an aFina refund request (`withdrawal`, requested by the `customer`, source `afinasubscriptions`) for the pro-rata rest of the first period, with evidence `withdrawn_at`, the subscription and period ids, the consent mode, text version and time, `immediate_start_requested`, `waiver_acknowledged` (true only for a content-mode waiver, which is refused before a request is filed) and the pro-rata charge; no personal data. A repeat returns the same request. Nothing is refunded and access stays until a manager decides in aFina's Payments tab. An approval whose refund aFina holds ends access (`withdrawn`), records the refund as the period's withdrawal and asks the provider to cancel; the buyer is mailed the decision either way.

**Confirmation.** The consumer must get a confirmation on a durable medium no later than the start of access (LB-SK-CONSUMER-17-12-B).

- When the first period is accepted, the same transaction makes the confirmation due in `afsub_consents` (an outbox row). After the commit, and from the tick, the package fires the string event `aFinaSubscriptions.ConsentRecorded`.
- The event carries `Consents::confirmation()`: subscription id, environment, user id, plan, mode, `text_key` with `text_replace`, `text_version`, `accepted_at`, `period_days` and the order.
- A confirmation counts as announced only when every listener returned. Each attempt first claims the row with a 10-minute lease, so a process that stopped between the claim and the event is retried once the lease runs out. A listener that throws leaves it pending with the exception class in `announce_error`, and it is retried after a back-off that doubles from 1 minute up to 60.
- Delivery is at least once: a listener tells repeats apart by `subscription_id`.
- Without any listener nothing is sent, no attempt counts and `announce_error` is `no_listener`.
- The tick reports undelivered confirmations as `unannounced` and logs a warning while there are any.
- The package's own mail listener sends it (see [Mails](#mails)) once the consent is linked to the initial period's order; only then is a confirmation claimed.

**Retention.** Consent evidence holds only the minimal data (LB-EU-GDPR-5-1-CE). It is purged by the tick `withdrawal.retention_years` (3) years after the subscription ended, or after the consent of a checkout that was never concluded (LB-SK-CIVIL-101).

Orders are the shop's accounting documents and the shop keeps them (LB-SK-ACCOUNTING-35-3-C).

## States

Only the consumer of the kernel's events and the scheduled tick change the state. Each change runs in one transaction with the outbox, under locks taken in this order: member, then subscription, then period.

The status is derived from the newest provider state (by kernel `revision`), the accepted periods and the clock. A provider that reports a subscription active does not by itself pay for it: access lasts as long as accepted periods cover it. Coverage is contiguous: it runs from the provider's current period through the accepted periods that follow without a gap, and stops at the first period that is missing or was not accepted. An accepted period after such a gap pays for access only once the provider's current period reaches it. A period without an end, when the provider names no current period end either, is open-ended: its run takes every later period. After the last accepted period ends, access waits `renewal_wait_hours` (24 by default) for the renewal invoice; a renewal that arrived and was not accepted ends access at that period end.

| status | when | access |
|---|---|---|
| `incomplete` | not paid yet, or anything unknown | no |
| `active` | provider active, covered by accepted periods | yes, until they end (plus the renewal wait) |
| `canceled` | paid, cancels at the period end | yes, until the period end |
| `past_due` | a renewal failed and the provider still retries | yes, until `grace_until` |
| `grace` | the provider gave up, but the site's grace window is still open | yes, until `grace_until` |
| `ended` | the period, the paid coverage or the grace window passed, or the provider ended the subscription | no |

`trialing` is reserved: the kernel does not report trials yet.

The grace window (`grace_days`, 7 by default) is counted from the first failed attempt. A failed invoice of a subscription that is not linked yet is held in `afsub_failures` and applied with the subscription's first provider state, so the window still opens at that attempt. When that state is active, the held failures observed up to that state are dropped, because that recovery ended them; later ones open the next window.

Known limit: a subscription keeps only its earliest open failure (`failing_since`). If a failure from before an active state and one from after it both reach an already linked subscription before that active state does, the active state clears both, and a later past_due starts the window at its own observation instead of at the later failure.

**Only the provider ends billing.** The package never asks the provider to cancel a subscription because a payment failed.
- When the grace window runs out, the tick ends **access** locally: the status becomes `ended`, the level is removed (`grace_expired`) and no further allowance is granted. The provider is not called.
- The provider's own dunning ends billing. When it gives up and cancels the subscription, the package records that from the provider's state as usual.
- A payment that arrives later is a normal recovery. The paid period restores access once the provider reports the subscription active, and that period's allowance is granted.
- If the provider cancels before the grace window ends, access stays in `grace` until the window closes.

**Requirement: configure the provider's dunning to cancel after the final retry.** Otherwise a subscription whose payments keep failing stays billable at the provider indefinitely, and the member cannot start a new one (`billing_active`).
- For Stripe Billing, set the subscription status for when all retries for a payment fail to cancel the subscription. This is in the Billing revenue-recovery (retries) settings of the Stripe Dashboard.
- aFinaStripe (F09) should state this requirement too.

How events are handled:

- An older or repeated `SubscriptionChanged` changes nothing.
- A `SubscriptionInvoicePaid` is recorded once per invoice.
- An invoice that arrives before its subscription is linked waits as `unlinked` until the link appears.

### Billing periods

Each paid invoice becomes one period: one order, then `SubscriptionInvoices::allocate()`. The allocation releases the `PaymentCaptured` that the kernel holds, so the ledger and refunds work on that period alone.

- **sCommerce orders** have one virtual line: the plan SKU, the invoice amount and currency, and a tax split from `tax.rate_bp`. They also carry `meta.integration.environment` and the connection's aFina payment method.
- **Never paid:** a period in another currency, of an unknown plan, or whose payment was already allocated elsewhere is flagged for attention and gives no access for its time.
- **Proration:** the extra charge of an upgrade (`billing_reason = update`) is its own period.

## Manager module

The module **Subscriptions** (under Modules) has three views:

- **Plans:** each plan's level, interval, price, SKU, provider price id per environment (the aFina mapping `plan_price`, else `price_refs`), allowances and how many subscriptions give access through it.
- **Subscribers:** linked subscriptions, newest first, filtered by status or user id: plan, status, period end, grace end and access end. A member appears by user id and a masked e-mail.
- **Member:** one subscription: its state, the withdrawal window, its paid periods with their orders and refunds (aFina's and the provider's own), the credits decisions after refunds, the mails sent, and the history: checkout, paid periods, status and plan changes, failed attempts, refunds and the end of access.

### Permissions

| key | gives |
|---|---|
| `subscriptions_view` | the module |
| `subscriptions_manage` | reserved for changes other than refunds |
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

The package mails members through the site's mail settings (`evo()->sendmail()`), to the e-mail of the web user. Each mail goes out once per subscription and occasion (`afsub_mails`):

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

- A mail counts as sent only after the mailer returned. A failure keeps it pending, with the error code and a back-off.
- A mail whose occasion passed before it went out (the member paid, the cancel was taken back) is skipped.
- The consent confirmation is the package's own listener of `aFinaSubscriptions.ConsentRecorded`. It waits until the consent is linked to the order of the initial period, so it never goes out without that order. When the mail fails, the listener throws, so the outbox keeps the confirmation pending and retries it.
- `mails.enabled = false` turns all of them off, the operator mails included; a site that sends the confirmation itself then listens to the event. `mails.member = false` turns off only the mails to members, `mails.operator = false` only the operator alerts.

## MCP tools

With eMCP installed (and its permission and destructive markers), the package registers five tools on the server `mcp.server` (`content`):

| tool | permission | does |
|---|---|---|
| `subscriptions.health` | `subscriptions_view` | read only: counts per status, past-due and grace subscriptions, those whose access ends within `days` (7), undelivered consent confirmations, failing mails, open refunds, credits decisions waiting |
| `subscriptions.member` | `subscriptions_view` | read only: one subscription by id or user id, as on the member page (with `revocations` and the end-now proposal `revoke_preview`); the e-mail is masked |
| `subscriptions.refund` | `subscriptions_refund` (and `afina_refund`) | destructive: refund last invoice and end now, with a reason and optionally `revoke` (credits per kind). Refused without eMCP's destructive tools and the `mcp:destructive` scope, also on an eMCP that does not gate it |
| `subscriptions.retry` | `subscriptions_refund` (and `afina_refund`) | destructive: Retry for one paid period (`period`, from `subscriptions.member`), as on the member page: a failed refund once more for what is due less what was refunded since, a failed or unasked provider cancel. Never a second refund. The same `mcp:destructive` gate |
| `subscriptions.revoke` | `subscriptions_refund` (and `afina_refund`) | destructive: decides a waiting credits decision (`revocation`, `revoke`, optional `reason`). The same `mcp:destructive` gate |

## Events

All events are published through the aFina outbox. Their source is `afinasubscriptions`.

### MembershipLevelChanged v1

Published when a member's level or payment flag changes, or the plan or subscription that gives the level does (e.g. monthly to yearly of the same level: a new revision with the same `level` and reason `plan_changed`); a repeat publishes nothing. The entity type is `member` and the id is `<environment>:<user id>`.

| member | |
|---|---|
| `local_user_id` | web user id, as digits |
| `environment` | `live` or `test` |
| `level` | the highest level paid for by the member's subscriptions; absent when none gives one |
| `previous_level` | the level before; absent when there was none |
| `past_due` | `true` when the access is kept only by the grace window |
| `reason` | `subscribed`, `upgraded`, `downgraded`, `past_due`, `recovered`, `ended`, `grace_expired`, `plan_changed` |
| `revision` | counts from 1, per member |
| `changed_at` | the provider time of the fact, or the deadline that passed; never the time it was processed |
| `subscription_id`, `plan_code`, `access_until` | optional |

### AllowanceGranted v1

Published once for each paid period and allowance kind of the plan, on `create` and `cycle` invoices. Set `allowances_on_update` to also grant on `update` invoices. The entity type is `subscription` and the id is the subscription uuid.

The shape is exactly the one aPaywall consumes:

| member | |
|---|---|
| `allowance_id` | `afsub:<period uuid>:<kind>`; a repeat adds nothing |
| `environment`, `local_user_id` | as above |
| `allowance` | the kind, e.g. `downloads` |
| `quantity` | from 1 to 1000 |
| `period_start`, `period_end` | RFC 3339 times with an offset; unused units lapse at the end |
| `subscription_id`, `plan_ref` | optional: the subscription uuid and the plan code |

### AllowanceRevoked v1

Published when a manager decides to take back part of a period's allowance after aFina confirmed a refund of it (see [Refunds](#refunds)), once per decision above 0. The entity type is `subscription` and the id is the subscription uuid, like the `AllowanceGranted` it reduces.

| member | |
|---|---|
| `allowance_id` | the granted allowance, `afsub:<period uuid>:<kind>` |
| `environment`, `local_user_id` | as above |
| `allowance` | the kind, e.g. `downloads` |
| `period_start`, `period_end` | the period, as in AllowanceGranted |
| `revoke` | units to take back, from 1 to 1000: the manager's decision |
| `proposed` | what the package proposed, from 0 to 1000 |
| `actor` | who decided, e.g. `manager:7` or `mcp:7` |
| `reason` | optional, at most 255 characters |
| `revision` | from 1 per `allowance_id`: each revision takes back `revoke` more; a repeat of a revision takes nothing |
| `subscription_id`, `refund_id` | optional: the subscription uuid and the aFina refund |

The package does not know what was used: the consumer takes back at most what is still unused.

### Consumed

The package consumes the kernel's `SubscriptionChanged`, `SubscriptionInvoicePaid` and `SubscriptionInvoiceFailed` with one consumer per environment, `afinasubscriptions/<env>/subscriptions.v1`, and `PaymentRefunded` and `RefundRequestDecided` with a second one, `afinasubscriptions/<env>/refunds.v1` (ids, amounts, codes and the manager's reason only). Their minimisation policies are installed unless the operator has configured one.

If the policy hides members the consumer needs, it fails permanently with `MINIMISATION_POLICY_MISSING`.

## Scheduler

`php artisan afsub:tick` runs every minute through the aFina schedule. Each step is bounded and safe to repeat. The tick never charges. It:

- lets deadlines pass;
- asks the provider cancel of a refund that ended access before the process stopped, once (no money moves);
- records refunds aFina failed after they ended access, and queues one operator mail per failed refund or cancel attempt;
- ends access for subscriptions whose grace window ran out, without calling the provider (only the provider's dunning ends billing);
- reads back scheduled changes that are still shown after their time;
- settles waiting periods;
- re-applies allocations that the kernel only reserved, from the package's own periods, least recently tried first (the kernel's `held()` has no cursor, so unrelated held invoices could fill its page);
- retries due `aFinaSubscriptions.ConsentRecorded` confirmations and counts those still undelivered (`unannounced`);
- purges consent evidence past its retention;
- queues the dunning mails that fell due and sends due mails.

## Tests

```sh
AFINA_PATH_TEST=../aFina EVO_CORE_PATH_TEST=../evolution/core php ../evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite uses the kernel's simulated recurring provider. The sCommerce writer tests run on PHP 8.4.

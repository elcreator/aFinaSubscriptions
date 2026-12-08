# aFinaSubscriptions

Subscriptions for Evolution CMS 3.5 on the aFina kernel. The site lists its plans and membership levels in config. Payment providers are reached only through aFina's recurring payments API (K48). The package then:

- keeps the state of each subscription;
- writes one order for every paid billing period;
- publishes the member's level, and the allowances of each period, for other packages.

The package has no screens and never charges anyone itself. It publishes a level; deciding what that level unlocks is up to the consuming package.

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
| `checkout($userId, $plan, $environment, WithdrawalConsent $consent, $successUrl, $cancelUrl, $intentKey)` | Opens the provider's checkout and returns `subscriptionId` and `redirectUrl`. The same intent key returns the same checkout while it is open. Once that checkout expired or the provider concluded it, the intent is spent: the same key passes the checks below again and, if allowed, opens a new checkout with a new provider key. A member has at most one open checkout per environment: another form for the same plan gets the same provider session, and one for another plan is refused with `checkout_open`. A checkout stays open until the provider links its subscription or it expires: at the later of `checkout.ttl_minutes` and the provider session's own expiry, when the provider reports one, because the kernel cannot expire a session early. `$userId` must be a valid `local_user_id` of the event contracts (`Events\UserId`: at most 10 digits), else `invalid_user`. |
| `changePlan($subscriptionId, $plan, $actorId)` | **Upgrade** (a higher level, a longer interval, or a dearer plan): applied now, with the provider's proration. With `upgrade.grant_on = paid` (the default) the higher level is given only once the prorated invoice is settled; `immediate` gives it as soon as the provider reports the new price. **Downgrade**: scheduled at the provider for the period end; the lower level applies as soon as the provider reports it. Choosing the current plan drops a scheduled change. |
| `cancel($subscriptionId, $atPeriodEnd, $actorId)`, `resume($subscriptionId, $actorId)` | Cancels, or takes back a cancellation at the period end. |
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

The package stores the mode, the consent time, the text version, the withdrawal period and the plan with the subscription. The consent is linked to the order of the first paid period.

**Window and amount.** `Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow` answers two questions:

- `state($subscriptionId)`: whether the window is open. It runs from the conclusion of the contract, that is the first paid period. Renewals and plan changes open no new window (LB-CJEU-C-565-22). In `content` mode it is never open. A time before the conclusion is not in the window (`before_conclusion`).
- `proRata($subscriptionId, $withdrawnAt)`: what the consumer owes for the first period, pro rata temporis (LB-CJEU-C-641-19), and what to refund. It returns null whenever the window is not open at `$withdrawnAt`, including before the conclusion.

The refund itself, and the withdrawal function of the online interface (LB-SK-CONSUMER-20A), belong to R02 and the site.

**Confirmation.** The consumer must get a confirmation on a durable medium no later than the start of access (LB-SK-CONSUMER-17-12-B).

- When the first period is accepted, the same transaction makes the confirmation due in `afsub_consents` (an outbox row). After the commit, and from the tick, the package fires the string event `aFinaSubscriptions.ConsentRecorded`.
- The event carries `Consents::confirmation()`: subscription id, environment, user id, plan, mode, `text_key` with `text_replace`, `text_version`, `accepted_at`, `period_days` and the order.
- A confirmation counts as announced only when every listener returned. Each attempt first claims the row with a 10-minute lease, so a process that stopped between the claim and the event is retried once the lease runs out. A listener that throws leaves it pending with the exception class in `announce_error`, and it is retried after a back-off that doubles from 1 minute up to 60.
- Delivery is at least once: a listener tells repeats apart by `subscription_id`.
- Without any listener nothing is sent, no attempt counts and `announce_error` is `no_listener`.
- The tick reports undelivered confirmations as `unannounced` and logs a warning while there are any.
- A mail sender, such as the shop's order mail or the site, listens to it. Who sends the confirmation is an owner question.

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

The grace window (`grace_days`, 7 by default) is counted from the first failed attempt. A failed invoice of a subscription that is not linked yet is held in `afsub_failures` and applied when the subscription is linked, so the window still opens at that attempt. When the window runs out, the tick ends access and asks the provider once to end the subscription. If a newer paid state arrives before the provider took the cancel, the subscription comes back.

**Grace-end cancel and recoveries.** No database lock is held over a provider call, so the cancel is protected in three steps:

1. **Claim.** Under the subscription's locks, the tick writes a claim (`grace_cancel_claim`, `grace_cancel_claimed_at`). A recovery applied while the claim stands (a paid period, or the provider reporting the subscription active) is still recorded, and it marks the claim `superseded`.
2. **Re-read.** Right before the cancel, the tick reads the subscription from the provider. If it is no longer past due, nothing is sent and the claim is dropped.
3. **Remediation.** A recovery can still land during the provider round trip, between the read and the cancel. If the provider took a cancel whose claim was superseded, or a payment arrives later for a subscription the grace-end cancel ended (paid at or after its `grace_until`), the money is not kept silently:
   - the period gets `refund_status = refund_due`, with `refund_reason` `recovered_after_grace_cancel` or `paid_after_grace_cancel`;
   - such a period pays for no access and grants no allowance, so access stays ended;
   - the string event `afsub.RecoveredAfterGraceCancel` is fired once per period, with metadata only: `period_id`, `subscription_id`, `environment`, `reason`, `grace_until` and `at`.

R02, the refund execution, consumes `refund_due`; until it exists the flag stays, and the tick counts it (`refund_due`) and logs a warning.

Allowances follow the same rule:
- A period paid while a claim stands gets `allowance_pending`. Its `AllowanceGranted` is published only when the claim resolves without a refund (the provider no longer past due, the cancel rejected, or the claim stale). A `refund_due` period never grants it.
- No grace-end cancel is asked once a payment from the start of the past-due window was accepted and kept. Such a payment is a recovery the provider has not reported yet. So an allowance published before a claim never needs taking back, and nothing publishes `AllowanceRevoked`, which is still only proposed.

How events are handled:

- An older or repeated `SubscriptionChanged` changes nothing.
- A `SubscriptionInvoicePaid` is recorded once per invoice.
- An invoice that arrives before its subscription is linked waits as `unlinked` until the link appears.

### Billing periods

Each paid invoice becomes one period: one order, then `SubscriptionInvoices::allocate()`. The allocation releases the `PaymentCaptured` that the kernel holds, so the ledger and refunds work on that period alone.

- **sCommerce orders** have one virtual line: the plan SKU, the invoice amount and currency, and a tax split from `tax.rate_bp`. They also carry `meta.integration.environment` and the connection's aFina payment method.
- **Never paid:** a period in another currency, of an unknown plan, or whose payment was already allocated elsewhere is flagged for attention and gives no access for its time.
- **Proration:** the extra charge of an upgrade (`billing_reason = update`) is its own period.

## Events

All events are published through the aFina outbox. Their source is `afinasubscriptions`.

### MembershipLevelChanged v1

Published when a member's level or payment flag changes. The entity type is `member` and the id is `<environment>:<user id>`.

| member | |
|---|---|
| `local_user_id` | web user id, as digits |
| `environment` | `live` or `test` |
| `level` | the highest level paid for by the member's subscriptions; absent when none gives one |
| `previous_level` | the level before; absent when there was none |
| `past_due` | `true` when the access is kept only by the grace window |
| `reason` | `subscribed`, `upgraded`, `downgraded`, `past_due`, `recovered`, `ended`, `grace_expired` |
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

### AllowanceRevoked (proposed, not published)

A refund of a subscription period could withdraw that period's allowance. The proposed payload is `allowance_id`, `environment`, `local_user_id`, `quantity` and `revoked_at`. It would be published when aFina reports a refund of the period's payment. It is not part of v1.

### Consumed

The package consumes the kernel's `SubscriptionChanged`, `SubscriptionInvoicePaid` and `SubscriptionInvoiceFailed`. There is one consumer per environment: `afinasubscriptions/<env>/subscriptions.v1`. Its minimisation policy is installed unless the operator has configured one.

If the policy hides members the consumer needs, it fails permanently with `MINIMISATION_POLICY_MISSING`.

## Scheduler

`php artisan afsub:tick` runs every minute through the aFina schedule. Each step is bounded and safe to repeat. The tick never charges. It:

- lets deadlines pass;
- ends subscriptions whose grace window ran out, and asks the provider to cancel them: claimed under the lock, re-read at the provider, then canceled (see *Grace-end cancel and recoveries*);
- reads back scheduled changes that are still shown after their time;
- settles waiting periods;
- re-applies allocations that the kernel still holds;
- retries due `aFinaSubscriptions.ConsentRecorded` confirmations and counts those still undelivered (`unannounced`);
- sends pending `afsub.RecoveredAfterGraceCancel` alerts and counts the periods waiting for a refund (`refund_due`);
- purges consent evidence past its retention.

## Tests

```sh
AFINA_PATH_TEST=../aFina EVO_CORE_PATH_TEST=../evolution/core php ../evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite uses the kernel's simulated recurring provider. The sCommerce writer tests run on PHP 8.4.

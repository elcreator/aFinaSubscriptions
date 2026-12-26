# Commands and withdrawal

Use `Elcreator\aFinaSubscriptions\Subscriptions\Subscriptions` from the container:

| Method | Does |
|---|---|
| `checkout($userId, $plan, $environment, WithdrawalConsent $consent, $successUrl, $cancelUrl, $intentKey, ?PostalAddress $address = null)` | Opens the provider's checkout and returns `subscriptionId` and `redirectUrl`. The same intent key returns the same checkout while it is open. Once that checkout expired or the provider concluded it, the intent is spent: the same key passes the checks below again and, if allowed, opens a new checkout with a new provider key. A member has at most one open checkout per environment: another form for the same plan gets the same provider session, and one for another plan is refused with `checkout_open`. A checkout stays open until the provider links its subscription or it expires: at the later of `checkout.ttl_minutes` and the provider session's own expiry, when the provider reports one; a data-subject erasure may expire the session at the provider first (`docs/privacy.md`). A member whose earlier subscription ended here but can still be billed by the provider (provider status active, past_due or incomplete, and no cancel at a period end that has passed) is refused with `billing_active`, so the page can offer to pay the open invoice or update the payment method instead. `$userId` must be a valid `local_user_id` of the event contracts (`Events\UserId`: at most 10 digits), else `invalid_user`. `$address` is the payer's address, see [below](#the-payers-address). |
| `changePlan($subscriptionId, $plan, $actorId)` | **Upgrade** (a higher level, a longer interval, or a dearer plan): applied now, with the provider's proration. With `upgrade.grant_on = paid` (the default) the higher level is given only once the prorated invoice is settled. A provider that can (aFina `ChangesPriceWhenPaid`, e.g. Stripe `pending_if_incomplete`) is asked to move the price only once that invoice is paid: until then the old plan bills, the member's `pending_upgrade` shows the plan waiting, another upgrade is refused (`upgrade_pending`), and a failed top-up keeps the old plan without a grace window or dunning. `immediate` gives the level as soon as the provider reports the new price. **Downgrade**: scheduled at the provider for the period end; the lower level applies as soon as the provider reports it. Choosing the current plan drops a scheduled change. |
| `cancel($subscriptionId, $atPeriodEnd, $actorId)`, `resume($subscriptionId, $actorId)` | Cancels, or takes back a cancellation at the period end. A subscription that ended here but can still be billed by the provider (the `billing_active` rule above) can be canceled now, or at its period end while the provider reports it active, so the member can stop that billing and start a new subscription. |
| `forUser($environment, $userId)` | Lists the user's subscriptions, without any provider references. |

A refusal throws `SubscriptionRefused`. Its `refusal` code is stable and safe to show, and `messageKey()` gives the matching `lang/en` message. Every mutation goes through the kernel's idempotent operation runner, keyed by subscription, revision and target, so a double click charges once.

### The payer's address

Every paid period becomes an order, and an order without the payer's address cannot be invoiced. So ask for the address on the subscribe page and pass it to `checkout()`. aFina's [address rule](https://github.com/elcreator/aFina/blob/main/docs/scommerce-adapter.md#the-address-every-order-needs) (an aFina that has `Addresses\AddressRule`) says what is complete: country, street, city and, where the country has them, the postal code.

```php
use Elcreator\aFina\Commerce\PostalAddress;

try {
    $result = $subscriptions->checkout($userId, 'silver-monthly', 'live', $consent, $successUrl, $cancelUrl, $intentKey, new PostalAddress(
        line1: $form['street'],
        city: $form['city'],
        postcode: $form['zip'],
        countryText: $form['country'],   // a code such as SK, or the name of one country
    ));
} catch (SubscriptionRefused $e) {
    $message = __($e->messageKey());
    $fields = array_map('__', $e->missingMessageKeys());   // ['street' => 'Enter your street and number.', ...]
}
```

- **The rule is on** (a new aFina installation, or once you pressed **Require the address** in aFina's Reviews): `checkout()` without a complete address is refused with `address_required`. `$e->missing` names the fields (`country`, `street`, `city`, `postcode`), and nothing is stored or sent to the provider. This also goes for a repeated form of a checkout that is still open.
- **The rule is off** (a site that ran before aFina had it): nothing is refused. The Subscriptions module shows a warning on every view except Member, and if any of the newest 20 subscriptions were opened without a complete address, how many; `subscriptions.health` has the same numbers in `payer_addresses`. Change the page, open a test subscription, then switch the rule on.
- Renewals, plan changes, cancellations and refunds never ask for an address.
- Kept are the country, region, city, street (`line1` and `line2` in one line) and postal code, not `name` or `company`. A later form of the same open checkout replaces the address, but not a complete one with an incomplete one.
- With an older aFina the address is neither asked for nor kept.

How the orders get it: [Billing periods](states.md#billing-periods).

### Withdrawal

The legal basis of every rule here is in [docs/legal-basis.md](legal-basis.md). Defaults the owner still has to confirm are listed there as owner questions.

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

The package stores the mode, the consent time and its time zone, the text version, the withdrawal period, the buyer's country and the plan with the subscription. The consent is linked to the order of the initial (`create`) period, also when a renewal is settled before it.

**Window and amount.** `Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow` answers two questions:

- `state($subscriptionId)`: whether the window is open, its last day (`last_day`) in the time zone it is counted in (`zone`) and the first moment after it (`closes_at`, UTC). It runs from the conclusion of the contract, that is the first paid period. Renewals and plan changes open no new window (LB-CJEU-C-565-22). In `content` mode it is never open. A time before the conclusion is not in the window (`before_conclusion`).
- `proRata($subscriptionId, $withdrawnAt)`: what the consumer owes for the first period, pro rata temporis (LB-CJEU-C-641-19), and what to refund. It returns null whenever the window is not open at `$withdrawnAt`, including before the conclusion.

**The last day.** The day of the contract does not count, and the window ends with the last hour of the last day (LB-EU-REG-1182-3), in the site's time zone at the consent, which is kept with it.

- A last day that is a Saturday, a Sunday or a public holiday moves on to the next working day (LB-EU-REG-1182-3-4). Holidays count in the seller's country (`withdrawal.seller_country`) and in the buyer's (the country of the address kept from the opening): the day must be a working day in both.
- Slovakia (LB-SK-HOLIDAYS) and Czechia (LB-CZ-HOLIDAYS) are built in and checked for 2026 and 2027; later their days still count, but the country is shown as missing until the package is updated. A seller or buyer in any other country needs its list in `withdrawal.holidays`: see [Public holidays of your country](configuration.md#public-holidays-of-your-country).
- A country without a list, a buyer without a known country or a seller country not set never shortens the window: weekends and the other list still count. The module shows what is missing on every view except Member, and so do `subscriptions.health` (`withdrawal_holidays`) and `php artisan afsub:withdrawals`.
- An end that `state()` has returned is kept with the consent and never made earlier, also when a list, the seller country or the site's time zone changes. Staff views (the member page, `subscriptions.member`, `afsub:withdrawals`) keep nothing; pass `keep: false` for such a read.

`php artisan afsub:withdrawals` also lists withdrawals to check. It refunds nothing:

- `refused`: the member asked, was refused as `withdrawal_closed`, and the window as counted now was still open. The first such refusal of a subscription is kept in its history (`withdrawal_late`).
- `canceled` and `possible`: consents older than this rule, whose window was counted as 14 times 24 hours and ended too early. Refusals were not recorded then, so nobody can say from the data who was refused; `canceled` means the subscription was canceled between the two ends.

To accept one, carry out the withdrawal on the member page with the time the customer withdrew.

A manager carries out a declared withdrawal with its pro-rata refund (see [Refunds](manager.md#refunds)). The consumer's withdrawal function of the online interface (LB-SK-CONSUMER-20A) is the site's: it calls `Refunds::requestWithdrawal($subscriptionId, $userId)` for the signed-in member. That files an aFina refund request (`withdrawal`, requested by the `customer`, source `afinasubscriptions`) for the pro-rata rest of the first period, with evidence `withdrawn_at`, the subscription and period ids, the consent mode, text version and time, `immediate_start_requested`, `waiver_acknowledged` (true only for a content-mode waiver, which is refused before a request is filed) and the pro-rata charge; no personal data. A repeat returns the same request. Nothing is refunded and access stays until a manager decides in aFina's Payments tab. An approval whose refund aFina holds ends access (`withdrawn`), records the refund as the period's withdrawal and asks the provider to cancel; the buyer is mailed the decision either way.

**Confirmation.** The consumer must get a confirmation on a durable medium no later than the start of access (LB-SK-CONSUMER-17-12-B).

- When the first period is accepted, the same transaction makes the confirmation due in `afsub_consents` (an outbox row). After the commit, and from the tick, the package fires the string event `aFinaSubscriptions.ConsentRecorded`.
- The event carries `Consents::confirmation()`: subscription id, environment, user id, plan, mode, `text_key` with `text_replace`, `text_version`, `accepted_at`, `period_days` and the order.
- A confirmation counts as announced only when every listener returned. Each attempt first claims the row with a 10-minute lease, so a process that stopped between the claim and the event is retried once the lease runs out. A listener that throws leaves it pending with the exception class in `announce_error`, and it is retried after a back-off that doubles from 1 minute up to 60.
- Delivery is at least once: a listener tells repeats apart by `subscription_id`.
- Without any listener nothing is sent, no attempt counts and `announce_error` is `no_listener`.
- The tick reports undelivered confirmations as `unannounced` and logs a warning while there are any.
- The package's own mail listener sends it (see [Mails](manager.md#mails)) once the consent is linked to the initial period's order; only then is a confirmation claimed.

**Retention.** Consent evidence holds only the minimal data (LB-EU-GDPR-5-1-CE). It is purged by the tick `withdrawal.retention_years` (3) years after the subscription ended, or after the consent of a checkout that was never concluded (LB-SK-CIVIL-101, the limitation period in Slovakia: set the one of your country).

Orders are the shop's accounting documents and the shop keeps them (LB-SK-ACCOUNTING-35-3-C).

# States and billing periods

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
- **Delivery:** with an aFina that has [electronic delivery](https://github.com/elcreator/aFina/blob/main/docs/scommerce-adapter.md#electronic-delivery) (later than 0.1.80), the order's delivery method is *Electronically* and its line has the reason `subscription`, unless the plan has `electronic` = `false`. Plan products bought through the cart get the same reason. Earlier period orders are not rewritten; aFina reads them by the same rule while their plan is in the config. With an older aFina the order has no delivery method, as before. When the product of a plan with `electronic` = `false` has the type Virtual in sCommerce, aFina still reads it as `digital`; give it another type. The order's language is the site's own.
- **Payment method:** `payment_info.method` is the key of the aFina method in sCommerce, `afina_<connection>_<orders.method_code>`. A test period names the live connection in `connections.live` when it has the same provider, because aFina adds methods for live connections only. Orders written before this key had the `afina` prefix keep the old value, because changing it would send every one of them to your integrations again as a changed order. Their payments, and refunds from the Subscriptions module, do not use it. On their sCommerce page, *Refund* works with the sCommerce after 1.4.2, once `afina:scommerce:scan` has named the method of the payment, and stays missing with 1.4.2. The sCommerce after 1.4.2 refuses a pay link of such an order, but the order is written only for an invoice that is already paid.
- **Payer's address:** with an aFina that has the [address rule](commands.md#the-payers-address), the order gets the payer's address in `user_info.address`:
  1. the one of the subscription's earliest order whose address is complete. This is normally the first order, so an address you correct or complete there is used for all later periods;
  2. else the one given when the subscription was opened.

  The address in the user's profile is not used, because nothing says that it is the payer's, and neither is one changed in the provider's customer portal, because aFina does not report it. To change the address of a running subscription, correct it in that earliest order. Orders already written are never changed.

  A paid period is always recorded. Without any known address, as for subscriptions opened before this, its order is written without one, and aFina asks a person for it (*Address of an order* in **Modules > aFina > Reviews**) before it is invoiced. Once it is filled in, the later periods use it. With the `records` writer there is no order to carry the address.
- **Never paid:** a period in another currency, of an unknown plan, or whose payment was already allocated elsewhere is flagged for attention and gives no access for its time.
- **Proration:** the extra charge of an upgrade (`billing_reason = update`) is its own period.

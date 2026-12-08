# Changelog

## 0.1.0

- Plans and levels from config. Provider prices come from aFina mappings or config.
- Subscription state from the kernel's subscription events. Statuses: incomplete, active, canceled, past_due, grace and ended, with a grace window from the first failed attempt, also when that failure arrived before the subscription was linked.
- Access lasts as long as contiguous accepted periods from the provider's current period cover it, with a renewal wait. A renewal that is not accepted ends access at the previous period end, even when a later period was accepted.
- Plan changes go through aFina recurring payments: upgrades now with the provider's proration, downgrades scheduled at the period end. The higher level counts once the upgrade invoice is settled (`upgrade.grant_on`).
- One open checkout per member and environment: a second form never opens a second provider session. An intent key is reused only while its checkout is open. A checkout stays open until the later of the ttl and the provider session's expiry.
- One order per paid period, either in sCommerce or in the package's own records. Each is allocated with `SubscriptionInvoices::allocate()`.
- Events `MembershipLevelChanged` v1 and `AllowanceGranted` v1, published through the aFina outbox.
- Withdrawal: subscriptions follow the digital-service rules by default (`withdrawal.subscription_mode`); `WithdrawalWindow` reports the window and a pro-rata amount. The consent is stored with its mode and linked to the first period's order.
- `aFinaSubscriptions.ConsentRecorded` carries the data for the confirmation on a durable medium. It goes through an outbox with a lease and retries, at least once, until every listener took it.
- Consent evidence is purged `withdrawal.retention_years` after the subscription ended.
- `docs/legal-basis.md` records the legal basis of every legal constant.
- `afsub:tick`, a scheduled command for deadlines, grace-end cancellations, reconciliation and waiting allocations. A grace-end cancellation is claimed under the subscription's lock, re-read at the provider right before the call, and recorded only for the same grace window. Money from a recovery the cancel overtook is marked `refund_due` for R02, with the `afsub.RecoveredAfterGraceCancel` alert. Allowances of payments made while a claim stands wait for it, and no cancel is asked once a recovery payment was accepted.

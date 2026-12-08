# Changelog

## 0.1.0

- Plans and levels from config. Provider prices come from aFina mappings or config.
- Subscription state from the kernel's subscription events. Statuses: incomplete, active, canceled, past_due, grace and ended, with a grace window from the first failed attempt.
- Access lasts as long as accepted periods cover it, with a renewal wait. A renewal that is not accepted ends access at the previous period end.
- Plan changes go through aFina recurring payments: upgrades now with the provider's proration, downgrades scheduled at the period end. The higher level counts once the upgrade invoice is settled (`upgrade.grant_on`).
- One open checkout per member and environment: a second form never opens a second provider session.
- One order per paid period, either in sCommerce or in the package's own records. Each is allocated with `SubscriptionInvoices::allocate()`.
- Events `MembershipLevelChanged` v1 and `AllowanceGranted` v1, published through the aFina outbox.
- Withdrawal waiver stored with each subscription and linked to the first period's order.
- `afsub:tick`, a scheduled command for deadlines, grace-end cancellations, reconciliation and waiting allocations.

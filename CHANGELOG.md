# Changelog

## Unreleased

- Fixed: the sCommerce order of a paid period stored its payment method without the `afina` prefix, so it matched no method of the shop: sCommerce 1.4.2 offered no *Refund* on the order page and later versions refuse its pay link. New orders store the key of the method (`afina_<connection>_<code>`), and a test order the one of the live connection of the same provider. Orders already stored are not changed; see `docs/states.md`. If an integration maps payment methods by this code, map the new key too.
- Added: sCommerce orders of paid periods are delivered *Electronically* with the reason `subscription` on their line, and plan products bought through the cart are declared to aFina with the same reason. A plan of shipped goods or of a service done on site opts out with `electronic` = `false`. Earlier orders are not rewritten. Needs an aFina with electronic delivery (later than 0.1.80); an older one works as before. The order now also stores the site's language, as sCommerce's checkout does.
- Added: the agent skill `afinasubscriptions` for the `subscriptions.*` MCP tools (`skills/`, MIT) and its Claude Code plugin manifest.
- Fixed: the migration that adds the refund follow-up columns failed on a site with a table prefix (`no such table: afsub_subscriptions`), so `php artisan migrate` stopped there.
- Added: the package answers aFina's `afina:subject:find|export|erase` (`evo.SubjectData`) for its tables by the exact user id, also while it is switched off. Erasure unlinks a subscription that has ended and no longer bills and keeps its payment records without the user; a subscription that may still bill or has a refund in flight is left unchanged, marked as erasure requested (member page, `subscriptions.health` `erasure_requests`) and listed as `needs_review`. A replayed event never links an erased subscription again; refund commands refuse an erased subscription (`erased`) and a refund made elsewhere for it is skipped. Refunds, credit decisions, access ends and mails check the erasure under the subscription lock, so none lands on an erased subscription. A checkout that may still be paid is left for review: its provider calls stay unsettled, with no timeout, until an answer gives the session's expiry or a refusal, the provider links the subscription, or the erasure expires the session at a provider that can. A mail claimed before an erasure is not sent after it. See `docs/privacy.md`.
- Erasure leaves staff free-text reasons (`afsub_refunds.reason`, `afsub_revocations.reason`) unchanged, lists them in `needs_review` as `free_text_reason` and marks the rows themselves (`reason_review_at`, new migration), because aFina's subject command drops `needs_review`. The marked rows appear in `subscriptions.health` as `reason_reviews` (count and ids) and on the module's new Reasons to review tab, where `subscriptions_manage` clears a reason: it blanks the text and the mark and is logged in the subscription history (`reason_cleared`); `docs/privacy.md` describes the `ConsentRecorded` window and erasing after the subscription is closed.
- Changed: the switch `enable` is now `enabled`, read from `AFINASUBSCRIPTIONS_ENABLED`. Off, the package registers nothing in the core (consumers, schedule, command, Manager module, MCP tools, consent listener).
- Docs: `docs/configuration.md` lists every option of the package and where it is set; a test keeps it complete.
- Changed: README shortened to a pitch, features and install; the manuals moved to new `docs/` pages.
- A plan change within a level (monthly to yearly) publishes `MembershipLevelChanged` with a new revision, the same level and reason `plan_changed`.
- With `upgrade.grant_on = paid` and a capable provider (aFina `ChangesPriceWhenPaid`), an upgrade moves the price only once its prorated invoice is paid; the old plan bills meanwhile, another upgrade waits (`upgrade_pending`), a failed top-up starts no grace window or dunning.
- `AllowanceRevoked` v1: after a confirmed refund a manager decides how many credits to take back; the package proposes them in proportion to the refund, rounded down. Refund forms and `subscriptions.refund` take the decision; a refund made elsewhere waits on the member page; MCP `subscriptions.revoke`.
- Consumer `afinasubscriptions/<env>/refunds.v1` of `PaymentRefunded` and `RefundRequestDecided`.
- Buyer mails: a confirmed refund (amount, full or partial, bank delay, access ended, credits taken back) and the decision of a refund request. `mails.member` and `mails.operator` switch member mails and operator alerts apart.
- `Refunds::requestWithdrawal()` files the member's withdrawal as an aFina refund request with the consent and waiver evidence; an approval ends access and stops billing.

- Manager module Subscriptions: Plans, Subscribers and a member page with paid periods, refunds, mails and the history.
- Permissions `subscriptions_view`, `subscriptions_manage` and `subscriptions_refund`; the role Membership manager sees subscribers, payments and deliveries without refunds.
- Refund last invoice and end now, with a reason, through aFina's PaymentRefunder: one refund per period, never twice, also after a refund made in the provider's dashboard. Access ends at once and stays ended.
- A withdrawal in service mode refunds the pro-rata rest of the first period and ends access.
- Pending provider cancels are reconciled from later subscription states; failed cancels and refunds that failed after access ended show in health and on the member page, with a Retry action.
- A provider cancel interrupted before it was asked (process stopped right after the refund) shows in health (`cancel_unrequested`) and on the member page with Retry, and the tick asks it once.
- A refund whose provider cancel was left to a sibling refund shows on the member page with Retry once that sibling's cancel failed.
- A provider cancel answer is recorded only under the claim its call made: a call that outlived its claim and failed late keeps the cancel a tick reclaimed and confirmed with the same key.
- The tick's cancel resumes skip and count a row that throws (`cancel_resumes_failed`) instead of stopping the rest.
- One operator mail per refund or provider cancel attempt that failed after access ended (`mails.operator_email`, else the site sender), linking the member page.
- Mails: dunning on days 0 and 3, cancel confirmation and the consent confirmation, each once.
- The consent confirmation waits for the initial period's order.
- MCP tools `subscriptions.health`, `subscriptions.member`, `subscriptions.refund` and `subscriptions.retry` (both need `mcp:destructive`).

## 0.1.0

- Plans and levels from config. Provider prices come from aFina mappings or config.
- Subscription state from the kernel's subscription events. Statuses: incomplete, active, canceled, past_due, grace and ended, with a grace window from the first failed attempt, also when that failure arrived before the subscription was linked. An active state ends only the failures observed before it.
- Access lasts as long as contiguous accepted periods from the provider's current period cover it, with a renewal wait. A renewal that is not accepted ends access at the previous period end, even when a later period was accepted.
- Plan changes go through aFina recurring payments: upgrades now with the provider's proration, downgrades scheduled at the period end. The higher level counts once the upgrade invoice is settled (`upgrade.grant_on`).
- One open checkout per member and environment: a second form never opens a second provider session. An intent key is reused only while its checkout is open. A checkout stays open until the later of the ttl and the provider session's expiry. No new checkout while an earlier subscription can still be billed by the provider (`billing_active`); the member can cancel that one, although it ended here.
- One order per paid period, either in sCommerce or in the package's own records. Each is allocated with `SubscriptionInvoices::allocate()`.
- Events `MembershipLevelChanged` v1 and `AllowanceGranted` v1, published through the aFina outbox.
- Withdrawal: subscriptions follow the digital-service rules by default (`withdrawal.subscription_mode`); `WithdrawalWindow` reports the window and a pro-rata amount. The consent is stored with its mode and linked to the initial period's order, whichever invoice arrives first.
- `aFinaSubscriptions.ConsentRecorded` carries the data for the confirmation on a durable medium. It goes through an outbox with a lease and retries, at least once, until every listener took it.
- Consent evidence is purged `withdrawal.retention_years` after the subscription ended.
- `docs/legal-basis.md` records the legal basis of every legal constant.
- `afsub:tick`, a scheduled command for deadlines, reconciliation and waiting allocations; reserved allocations are retried from the package's own periods in turn. A grace window that runs out ends access only; the provider's dunning ends billing, and a later payment restores access with its allowance.

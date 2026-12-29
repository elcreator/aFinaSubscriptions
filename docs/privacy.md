# Data subjects: find, export, erase

aFina's `afina:subject:find|export|erase` commands fire the string event `evo.SubjectData` (see aFina's
`docs/privacy.md`). aFinaSubscriptions answers it for its own tables. The listener is registered in `register()`, so
it answers also while the package is switched off (`enabled = false`): the stored subscriptions stay subject to
export and erasure.

## Who is found

The package stores the Evolution CMS web user id (`local_user_id`) and, with an aFina that has the address rule, the
payer's address given when a subscription was opened, but no email and no provider customer id. A
subject is found only by the user id: `--user=42` or `--local=evo_user:42`. The match is exact, in both environments
(`live` and `test`). A subject named only by an email or an external id is not found here.

`find` always answers. `export` and `erase` answer only while the owner switched on aFina's
`privacy.shared_subject`. An erase without `--force` is a dry run and changes nothing.

## What is exported

The rows of the subject per table: the subscriptions, the member row, the open checkout, the payer's address, the withdrawal consents,
the paid periods, the grants, refunds, credit revocations, mails, history entries and failed renewal attempts of
those subscriptions. An actor id other than the member's own (`member:<id>`), such as a manager's, is left out.

## What an erasure does

A subscription is erased only when nothing can bill or refund it any more:

- its local status is `ended` and the provider reports it canceled (or never reported it);
- no refund of it is open (`intent`, `requested`, `pending`, `unknown`) and no provider cancel is open or failed;
- no credit decision after a refund is awaiting;
- or it is a checkout that never reached the provider and can no longer be paid: its checkout expired and every
  provider checkout call of it is settled. A call is settled by an answer that gives the session's expiry or a refusal
  (one such answer also settles the calls that already answered without one). A call whose answer was lost, or that
  is still running, stays unsettled with no timeout, until the provider links the subscription or the session is
  expired at the provider.

Before it decides, the erasure asks the provider to expire the session of such a checkout that may still be paid,
when the provider can (aFina's `RecurringPayments::expireCheckout()`) and the package knows the session from an
answer. Only a confirmed expiry counts; a dry run expires nothing.

Any other subscription is left unchanged and listed for review (see below).

| Table | Erasable subscription | Why |
|---|---|---|
| `afsub_subscriptions` | `local_user_id` becomes `erased`, `intent_key` and `deadline_at` are cleared, `erased_at` and the aFina `erasure_id` are set | Unlinked, not deleted: the row still ties the provider's subscription to the payment records, and an event for it is refused (`erased`) instead of opening a new link |
| `afsub_members` | Deleted, unless a subscription of the user in that environment is left for review | Derived state (level, past due); an ended subscription gives no level |
| `afsub_checkouts` | Deleted, with the same exception | Holds only the open checkout of the user |
| `afsub_checkout_calls` | Deleted | Provider checkout calls not settled yet; once the provider linked the subscription they no longer matter |
| `afsub_addresses` | Deleted | The payer's address given at the opening; it is only for the orders of coming periods |
| `afsub_consents` | `local_user_id` becomes `erased`; a confirmation not sent yet is not sent | The withdrawal consent is evidence for the contract; without the user it names no one. The buyer's country code and the time zone stay, as the end of the withdrawal period depends on them |
| `afsub_mails` | Mails not sent yet are deleted; `data` and `error` of the others are cleared | Nothing is mailed after the erasure; an error text may hold a recipient |
| `afsub_history`, `afsub_refunds`, `afsub_revocations` | An `actor_id` of `member:<id>` becomes `member:erased`; managers' actor ids and their reasons stay | Records of what the shop did; a manager's reason is written by staff and should not name the member |
| `afsub_refunds.reason`, `afsub_revocations.reason` | Unchanged; each non-empty one is listed for review as `free_text_reason` | Free text written by staff: it may name the member, so the operator reads it and edits it by hand |
| `afsub_periods`, `afsub_grants`, `afsub_failures` | Kept as they are | Payment and accounting records with no user column; unlinked through the subscription |

Not covered by this package:

- payments, events and deliveries in aFina, including the package's own events that carry `local_user_id`: aFina's
  erasure handles its own tables;
- the sCommerce orders written for paid periods (`orders.writer = scommerce`), which carry the user id as the
  order's buyer (`user_id`, `user_info.id`) and the payer's address (`user_info.address`). They are the shop's records and this package does not change them.
  With the `records` writer the period row of this package is the record, kept as in the table above.

A refund of an erased subscription's payment is refused by the package's refund commands (`erased`);
refund the payment in aFina instead. A refund made elsewhere for such a period is skipped: no credits are taken back
and no mail is sent. No mail of any kind, operator alerts included, is queued for an erased subscription.

Every writer of a subscription's effects (state events, refunds, credit decisions, access ends, mails queued or
sent) takes the subscription's row lock and checks `erased_at` under it; the erasure holds the same lock while it
decides. A mail holds that lock until the mailer returned, so an erasure waits for a mail that is going out. An effect
therefore lands either before the erasure, which then sees it (and may leave the subscription for review), or not at
all.

A replay or a late provider event for an erased subscription never links it again: a subscription state is skipped
as `erased`, and a paid invoice is recorded as an unlinked period that grants nothing.

### The address in aFina's records of mails

An aFina with `PackageMails` keeps a record of each mail it sent for this package (`afina_package_mails`), with the
member's address masked and as a keyed hash, but no user id. aFina finds these records by the e-mail address, and the
consent confirmation also by its order, so its own `find`, `export` and `erase` miss them when the subject is named by
the user id alone.

An erasure answered by this package removes the address itself: it takes the present e-mail of the web user and calls
`PackageMails::forget()`, before its own transaction and again after it, for a mail that was going out meanwhile. This
covers the records of all packages, and also a member whose subscription is left for review; a mail such
a member gets later is recorded with the address again, until the erasure is repeated. If aFina cannot look for
the address, the package reports a failure; repeat the erasure. That also finishes one that failed after the member was unlinked.

**Name the e-mail address too** (`--user=42 --email=...`):

- in `find` and `export`, or these records are not shown;
- in an erasure, when the web user was already deleted, has another address now, or `privacy.shared_subject` is off;
- when the member holds nothing in this package any more: it then does not answer.

## Subscriptions left for review

A subscription that may still bill or has a refund in flight is not erased silently and its billing is not broken.
The erasure:

- leaves it, its member row and its checkout unchanged;
- marks it with `erasure_requested_at`, shown on the member page and listed in `subscriptions.health` as
  `erasure_requests`;
- returns it in the package's answer as `needs_review`, one entry per subscription with the location, the row id
  and a reason: `subscription_not_ended`, `provider_not_canceled`, `checkout_open`, `refund_open` or
  `credit_decision_awaiting`. The row content is never included.
  An erased subscription's free-text staff reasons are listed the same way, by their own table and row id, with the
  reason `free_text_reason`; they do not hold the subscription back. The answer of the erasing run (and the dry run
  before it) lists them, but aFina drops `needs_review`, and once the subscription is erased it is no longer found.
  So the erasure also marks each such row itself with `reason_review_at`, and the mark stays until an operator clears it
  (below).

The operator decides: cancel the subscription at the provider (or refund and end it now) and erase again once it has
ended, or keep it until its paid period ends and erase then. The next erasure of the same subject erases it and
clears the mark.

aFina currently keeps only `package`, `locations`, `found`, `exported` and `erased` of a package's answer, so the
command output does not show `needs_review`. After an erasure, `afina:subject:find` still finds the subject in this
package while a subscription waits; the mark on the member page and in `subscriptions.health` names it.

### Free-text reasons marked for review

A refund's and a credit decision's reason is text a manager typed and may name the member. The erasure keeps the
record and the text, and marks the row (`afsub_refunds.reason_review_at`, `afsub_revocations.reason_review_at`). A
row marked by an earlier erasure keeps its first time. The marked rows are listed:

- in `subscriptions.health` as `reason_reviews`: the count, and per row the table (`location`), the row id, the
  subscription id and the time of the mark; never the text;
- in the module's **Reasons to review** tab, with the text.

The operator reads the text and, in the tab, clears it (`subscriptions_manage`): the reason is blanked, the mark is
removed and the subscription's history gets a `reason_cleared` entry with the manager and the row. The record itself
(amount, status, actor) stays.

## How long the payer's address is kept

The address stays while the subscription may bring another order. The tick deletes it:

- **30 days after a checkout that never became a subscription is over:** after its last form and after the provider
  session expired, whichever is later, once every provider call of it is settled;
- **30 days after a subscription is over:** it ended here, the provider canceled it, and no failed invoice is left
  unpaid. The days count from the last of its end, the provider's last state and the last payment;
- **400 days without news where a payment may still come:** the answer to a checkout call was lost or named no expiry,
  or the subscription ended here (or never got its first payment) while the provider has not canceled it, or canceled
  it with a failed invoice that can still be paid. 400 days leave room for a yearly renewal and its retries. This is the
  upper limit, so no address is kept for ever.

A payment that comes after that is still recorded. Its order takes the address from an earlier order of the
subscription, else aFina asks a person for it. Both terms are technical choices, not legal ones.

Only the names of the fields it lacked stay. The values are never written to the history, logs, events,
`subscriptions.health` or the module.

## Timing

Erase after the subscription is closed: the operator ends it first, and the erasure then runs within the GDPR
deadline to answer (up to one month, Art. 12(3)). An erasure of a user whose subscription still runs only marks it
for review.

### The `ConsentRecorded` window

`aFinaSubscriptions.ConsentRecorded` carries `local_user_id`. If an erasure runs between the moment the event is
selected for delivery and the moment it is sent, a third-party listener may still receive the user id: the erasure
cannot recall an event already on its way, and aFina's erasure handles its own event tables. The package's own
confirmation mail is not affected: it is sent under the subscription lock and is never sent for an erased
subscription.

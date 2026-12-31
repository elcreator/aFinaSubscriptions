---
name: afinasubscriptions
description: Looks after the paid memberships of an Evolution CMS site through aFinaSubscriptions eMCP tools. Use when a renewal failed, a member lost access or asks about their subscription, the owner wants to know who is at risk, or a subscription must be refunded and ended. Do NOT use for opening subscriptions, changing plans or prices, or refunds of one-off orders.
license: MIT
compatibility: Evolution CMS 3.5.9+ with evolution-cms/emcp, elcreator/afina and elcreator/afinasubscriptions installed; an MCP client connected to the site's eMCP server
metadata:
  version: "1.0.0"
  author: Artur Kyryliuk <mail@artur.work>
  tags:
    - evolution-cms
    - mcp
    - subscriptions
    - memberships
    - refunds
  package: elcreator/afinasubscriptions
---

# aFinaSubscriptions via eMCP

## Purpose

aFinaSubscriptions sells memberships billed by a payment provider through aFina. The
tools show which subscriptions are at risk, explain one member's subscription, and
carry out refunds and what follows them, acting as the manager who owns the eMCP
token.

Members appear by user id with a masked e-mail. No card or provider customer data is
returned.

## When to Use

Use when the owner asks who is about to lose access, why a member lost it, whether a
renewal failed, or asks to refund and end a subscription, retry a failed refund or
decide about credits after one.

Do NOT use for starting a subscription, changing a plan, price or card (the member
does that on the site, the owner in the config), for a plain cancel at the period
end, or for refunds of one-off orders (use the `afina` skill). For what a level opens
on the site use the `apaywall` skill.

## Prerequisites

- `tools/list` contains `subscriptions.*` tools. Otherwise eMCP, aFina or
  aFinaSubscriptions is missing or switched off, or the manager lacks
  `subscriptions_view`.
- Reading needs `subscriptions_view` and the `mcp:read` / `mcp:call` scopes.
- `subscriptions.refund`, `subscriptions.retry` and `subscriptions.revoke` need both
  `subscriptions_refund` and aFina's `afina_refund`, write and destructive tools
  enabled in eMCP, and the `mcp:write` and `mcp:destructive` scopes. They are hidden
  while destructive tools are off.
- `subscriptions.refund` and `subscriptions.retry` pay money back. With an eMCP that has spend control
  each also needs **Allow tools that spend money** in **Tools → MCP settings** and the `mcp:spend` scope.
- When only `evo.tools.*` are listed, the connection is compact (`/mcp/compact`): the tools
  named here are operations. `evo.tools.search` with `{"package": "afinasubscriptions", "detail": "names"}` lists
  them, with `{"names": ["<operation>"]}` it gives the schema; call each through the `gateway` it
  names, with the arguments shown here.

## Statuses

| Status | Meaning | Access |
|---|---|---|
| `incomplete` | not paid yet | no |
| `active` | paid | yes |
| `canceled` | paid, stops at the period end | yes, until the period end |
| `past_due` | a renewal failed, the provider still retries | yes, until `grace_until` |
| `grace` | the provider gave up | yes, until `grace_until` |
| `ended` | over | no |

## Instructions

1. **Start wide, then one member.** `subscriptions.health` for the overview,
   `subscriptions.member` for one subscription by `subscription` id or `user` id (the
   newest one of that user).
2. **Mind the environment.** With `user`, the default is `live`; pass
   `environment: "test"` for test subscriptions. Always say which one you report.
3. **Amounts are in minor units** (`690` `EUR` is 6.90 EUR).
4. **A refund cannot be undone and ends access at once.** `subscriptions.refund`
   returns the whole last paid period (less what was refunded of it before), however
   much of it was used, and asks the provider to cancel. Before calling it, read the member and tell the owner the member, plan,
   amount and currency, and that access ends now. Wait for an explicit yes.
5. **Give the real reason.** `reason` is kept with the refund. Use the owner's words
   and put no personal data into it.
6. **Decide credits openly.** `revoke_preview` in `subscriptions.member` proposes how
   many credits to take back. Pass the owner's decision as `revoke` with the refund;
   without it the decision waits for `subscriptions.revoke`.
7. **Read the receipt.** Check `refund_status`, `access_ended` and `provider_cancel`.
   `pending` or `unknown` is not finished: look again with `subscriptions.member`
   before retrying.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `subscriptions.health` | read | `days` (1-90, default 7), `environment`, `reasons_page` |
| `subscriptions.member` | read | `subscription` or `user`, `environment` |
| `subscriptions.refund` | destructive | `subscription`*, `reason`*, `revoke` (credits per kind, such as `{"downloads": 1}`) |
| `subscriptions.retry` | destructive | `subscription`*, `period`* (id from `paid_periods`) |
| `subscriptions.revoke` | destructive | `revocation`* (id from `revocations`), `revoke`* (0 takes nothing back), `reason` |

`*` required.

## Typical cases

### "Who is about to lose access?"

`subscriptions.health` `{"days": 14, "environment": "live"}`. Report `past_due` with
`grace_until`, then `expiring`. Mention `failing_mails`, `open_refunds.failed`,
`open_refunds.cancel_failed` and `awaiting_credit_decisions` when they are not empty.

### "Why did this member lose access?"

1. `subscriptions.member` `{"user": "42"}`.
2. Explain from `status`, `past_due_since`, `revoke_reason` and the `timeline`.
3. A failed payment is settled by the member: they update the card or pay the open
   invoice. A payment that arrives restores access by itself.

### "Refund and end this subscription"

1. `subscriptions.member`: find the last period in `paid_periods` that is not
   refunded, and `revoke_preview`.
2. Confirm the amount, the end of access and the credits with the owner.
3. `subscriptions.refund` `{"subscription": "<id>", "reason": "charged by mistake", "revoke": {"downloads": 1}}`.
4. When `package_refund.status` is `failed`, or its `cancel` is `failed`,
   `unrequested` or `uncovered`: `subscriptions.retry` with that period's `id`.

## Limitations

- Only the last paid period is refunded; earlier ones and partial amounts are not
  available here.
- A withdrawal within the legal period (pro-rata) is handled on the member page in
  the manager, not by a tool.
- Reasons marked for review after an erasure (`reason_reviews`) appear as a count and
  row ids; a manager reads and clears them in the **Subscriptions** module.

## Troubleshooting

A refusal has `error` and, for `refused`, the code in `refusal`.

| Symptom | Cause | Fix |
|---|---|---|
| Only `subscriptions.health` and `subscriptions.member` listed | Destructive tools off, or no `subscriptions_refund` | Enable them; ask for the permission |
| HTTP `403` naming `mcp:spend`, or a paid tool is not listed | Spend tools are off, or the token was issued without `mcp:spend` (no other scope includes it) | Ask the owner to turn on **Allow tools that spend money** and issue a token with `mcp:spend` |
| `forbidden` | Missing permission (`afina_refund` too) or the `mcp:destructive` scope | Ask the owner to grant it; recreate the token |
| `not_found` | Wrong id, or the user has none in this environment | Try the other `environment` |
| `reason_required` | Empty `reason` | Ask the owner for one |
| `nothing_to_refund` / `nothing_to_retry` | No paid period, or that period has no refund | Re-read the member |
| `refund_refused` / `refund_failed` | aFina or the provider refused; access was kept | Check the payment with the `afina` skill |
| `refund_failed_after_end` | Refused after access had ended | `subscriptions.retry`, or the provider's dashboard |
| `revoke_out_of_range` | More credits than are left of the allowance | Use 0 up to the remaining credits |
| `revocation_decided` | These credits were decided already | Nothing to do |
| `erased` | Erased for a data subject request | Refund the payment in aFina |

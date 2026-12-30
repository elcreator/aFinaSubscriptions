# MCP tools

With eMCP installed (and its permission and destructive markers), the package registers five tools on the server `mcp.server` (`content`):

| tool | permission | does |
|---|---|---|
| `subscriptions.health` | `subscriptions_view` | read only: counts per status, past-due and grace subscriptions, those whose access ends within `days` (7), undelivered consent confirmations, failing mails, open refunds, credits decisions waiting, subject erasures waiting for a subscription to stop billing (`erasure_requests`, see [Data subjects](privacy.md)), staff free-text reasons marked for review (`reason_reviews`: count and row ids, not the text), and whether the payer's address is required and how many of the newest subscriptions were opened without one (`payer_addresses`, see [The payer's address](commands.md#the-payers-address)), and what is missing to extend withdrawal periods by public holidays (`withdrawal_holidays`, see [Withdrawal](commands.md#withdrawal)) |
| `subscriptions.member` | `subscriptions_view` | read only: one subscription by id or user id, as on the member page (with `revocations` and the end-now proposal `revoke_preview`); the e-mail is masked |
| `subscriptions.refund` | `subscriptions_refund` (and `afina_refund`) | destructive: refund last invoice and end now, with a reason and optionally `revoke` (credits per kind). Refused without eMCP's destructive tools and the `mcp:destructive` scope, also on an eMCP that does not gate it |
| `subscriptions.retry` | `subscriptions_refund` (and `afina_refund`) | destructive: Retry for one paid period (`period`, from `subscriptions.member`), as on the member page: a failed refund once more for what is due less what was refunded since, a failed or unasked provider cancel. Never a second refund. The same `mcp:destructive` gate |
| `subscriptions.revoke` | `subscriptions_refund` (and `afina_refund`) | destructive: decides a waiting credits decision (`revocation`, `revoke`, optional `reason`). The same `mcp:destructive` gate |

**Spending.** `subscriptions.refund` and `subscriptions.retry` return money. With an eMCP that has `SpendsMoney`, such a call also needs `security.enable_spend_tools` (**Allow tools that spend money**, off by default) and the `mcp:spend` scope, which no older token has: turn it on and issue a new token. An older eMCP asks for the other scopes only.

The [`afinasubscriptions` skill](../skills/afinasubscriptions/SKILL.md) teaches an agent the usual cases (who is at risk, why a member lost access, refund and end) and when to ask the owner.

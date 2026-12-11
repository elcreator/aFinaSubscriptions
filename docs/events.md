# Events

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

Published when a manager decides to take back part of a period's allowance after aFina confirmed a refund of it (see [Refunds](manager.md#refunds)), once per decision above 0. The entity type is `subscription` and the id is the subscription uuid, like the `AllowanceGranted` it reduces.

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

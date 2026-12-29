# Configuration

This page lists every option of this package and where it is set. Options of the aFina kernel are in [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md); they are not repeated here.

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
'tax' => ['rate_bp' => 2300],                 // your rate, e.g. 23 % in Slovakia (LB-SK-VAT-27-1); prices include it
'withdrawal' => ['period_days' => 14, 'text_version' => '2026-12'],  // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
```

Each plan's provider price is looked up in two places, in this order:

1. the aFina mapping `plan_price` for that connection, with the plan code as the key;
2. `price_refs[environment]` in the plan's config.

An incoming price is matched back to its plan the same way. If no plan has that price, or two plans do, nothing is granted: the subscription is flagged `unknown_price` for attention.

Other keys of a plan:

| Key | Type, default | Meaning |
| --- | --- | --- |
| `title` | string up to 191, the plan code | The name on the order line. |
| `product_id` | int, `0` | The sCommerce product of the plan. With it or the `sku`, aFina knows the plan in a cart too. |
| `electronic` | bool, `true` | The plan is access, delivered electronically. `false` for shipped goods or a service done on site: the package then names no delivery method and no reason. See [Billing periods](states.md#billing-periods). |

An invalid plan config makes the consumer fail permanently with `CONFIG_INVALID`, listing every problem at once.

## Where options are set

| Place | What |
| --- | --- |
| File | Every key in the tables below. Override them in `core/custom/config/cms/settings/aFinaSubscriptions.php`; it is merged over the defaults in `config/aFinaSubscriptions.php` by top-level key only, so a section you return (for example `plans` or `tax`) replaces the whole default section. Copy the whole section and change the keys you need. |
| Environment variables | None. The package reads no environment variable. Use the file, and put no credentials in it: the payment connection holds them in aFina. |
| Manager | No settings screen. The Subscriptions module shows data; with both refund permissions it also has refund and withdrawal forms that return money and end access (see [Manager module](manager.md)). Permissions are set per role (see below). |
| aFina mapping | `plan_price` per connection: the provider price of a plan, with the plan code as the key. It wins over `price_refs`. |
| Language file | `withdrawal_text_service` and `withdrawal_text_content` (the checkout box). Bump `withdrawal.text_version` when you change the text. |

The tick (`afsub:tick`) and the consumers read the file when the application boots. A process that stays running, such as a queue worker, needs a restart after a change. Clear the cache if your site caches configuration.

## Options in `cms.settings.aFinaSubscriptions`

A number outside its stated range is moved to the nearest limit: `withdrawal.retention_years = 0` keeps evidence for 1 year, `grace_days = 500` gives 90. A value that is not a number gets the default. In `mails.dunning_days`, days outside 0-90 are dropped. An unknown `tax.rate_bp` (not a whole number from 0 to 10000) means no rate. An unknown choice, such as `orders.writer`, or a malformed `orders.method_code`, URL or email gets the default. Long text is cut to its limit.

### Main

| Key | Type, default | Meaning |
| --- | --- | --- |
| `enabled` | bool, `true`; env `AFINASUBSCRIPTIONS_ENABLED` | Off: no consumer, no schedule, no manager module, no MCP tools, no consent mail, no command; checkout is refused. Migrations, config and language files stay. |
| `levels` | list, `[]` | Membership levels, lowest first. The order decides upgrade (now) against downgrade (period end). |
| `plans` | map, `[]` | Plans by code. See the example above and [States](states.md). |
| `connections.live` | string or null, `null` | aFina connection id for live subscriptions. |
| `connections.test` | string or null, `null` | aFina connection id for test subscriptions. |
| `grace_days` | int 0-90, `7` | Days of access kept after a renewal fails, counted from the first failed attempt. |
| `renewal_wait_hours` | int 0-168, `24` | Hours of access kept after a period ends while the renewal invoice has not arrived yet. If it arrived and was not accepted, access ends at the period end. |
| `allowances_on_update` | bool, `false` | Also grant allowances on a paid price change, not only on a new or renewed period. See [Events](events.md). |

### Upgrade and checkout

| Key | Type, default | Meaning |
| --- | --- | --- |
| `upgrade.grant_on` | `paid` or `immediate`, `paid` | `paid`: the higher level once the prorated invoice is paid. `immediate`: when the provider reports the new price. |
| `checkout.ttl_minutes` | int 5-10080, `1440` | An open checkout blocks another one for the same member until it links a subscription or expires. |

### Withdrawal and tax

See [Commands and withdrawal](commands.md) and [Legal basis](legal-basis.md).

| Key | Type, default | Meaning |
| --- | --- | --- |
| `withdrawal.subscription_mode` | `service` or `content`, `service` | `service`: pro-rata refund within the period. `content`: the box waives the right once access starts. |
| `withdrawal.period_days` | int 0-365, `14` | Days of the withdrawal period. |
| `withdrawal.seller_country` | two letters or null, `null` | The seller's country. Its public holidays extend the withdrawal period, as the buyer's do. No country is assumed. Null: not set, and the module warns. |
| `withdrawal.holidays` | list of days per country, `[]` | Public holidays added to the built-in lists of `SK` and `CZ`: `MM-DD` every year, `YYYY-MM-DD` once, `easter-2` or `easter+1` by Easter Sunday, e.g. `['AT' => ['01-06', 'easter+39', '2027-10-26']]`. They only add days. See [Public holidays of your country](#public-holidays-of-your-country). |
| `withdrawal.text_version` | string up to 32, `'1'` | Version of the checkout text. A checkout with another version is refused. |
| `withdrawal.retention_years` | int 1-10, `3` | Years consent evidence is kept after the subscription ended. The default is the general limitation period in Slovakia (LB-SK-CIVIL-101); set the one of your country. |
| `tax.rate_bp` | int or null, `null` | Tax rate of the period orders in basis points (2300 = 23 %). Plan prices include it. |
| `tax.code` | string up to 32 or null, `null` | Tax code of the period orders. |

#### Public holidays of your country

The package works for a seller in any country. Lists for Slovakia (`SK`) and Czechia (`CZ`) are built in; for any other country, add its list:

```php
'withdrawal' => [
    // ... the other keys of the section: it replaces the default section as a whole
    'seller_country' => 'AT',
    'holidays' => [
        'AT' => ['01-01', '01-06', 'easter+1', '05-01', 'easter+39', '10-26' /* ... every other public holiday */],
    ],
],
```

1. Set `seller_country` to your two-letter ISO 3166-1 code.
2. Add **every** public holiday under the same code, from an official source. The module cannot tell a complete list from a partial one: one day in a year is enough for the country to count as listed.
3. Write a day of a fixed date as `MM-DD` and one that follows Easter Sunday of the Gregorian calendar as `easter+N` or `easter-N`. Write any other movable day, such as "the first Monday of May" or a substitute day, as `YYYY-MM-DD`, and add it again for each year.
4. Add the countries of your buyers the same way: the module names those without a list.
5. Run `php artisan afsub:withdrawals` to see the dates of this year and the next one, and what is still missing.

Saturdays and Sundays always count as days off and need no entry. The defaults follow EU consumer law. If your law differs, set `period_days` and `retention_years` to it.

### Orders

| Key | Type, default | Meaning |
| --- | --- | --- |
| `orders.writer` | `auto`, `scommerce` or `records`, `auto` | `auto`: sCommerce when installed, else period records of this package. |
| `orders.method_code` | string `[a-z][a-z0-9_]{0,31}`, `card` | aFina method code of the connection in sCommerce. Add that method for the live connection (`afina:scommerce-payment-method`), or the orders name a method the shop does not have. |

### Mails

See [Mails](manager.md#mails). There is no setting for the sender: it is a mailer the site bound, else aFina, else `evo()->sendmail()`
([How mails are sent](manager.md#how-mails-are-sent)).

| Key | Type, default | Meaning |
| --- | --- | --- |
| `mails.enabled` | bool, `true` | Off: no mail at all. |
| `mails.member` | bool, `true` | Mails to members. |
| `mails.operator` | bool, `true` | Alerts to the operator. |
| `mails.dunning_days` | list of days 0-90, `[0, 3]` | Days after the first failed renewal on which the member is told to pay. `[]` sends none. |
| `mails.account_url` | absolute URL, `''` | The member's account page, linked from mails. |
| `mails.operator_email` | email, `''` | Who is told of a failed refund or cancel. Empty: the site's `emailsender`. |
| `mails.manager_url` | absolute URL, `''` | Manager URL for the link in operator mails. Set it: cron may see a localhost URL. |

### Manager, MCP and reconcile

| Key | Type, default | Meaning |
| --- | --- | --- |
| `manager.enabled` | bool, `true` | Registers the Subscriptions module in the manager. |
| `mcp.enabled` | bool, `true` | Registers the tools when eMCP is installed. See [MCP tools](mcp.md). |
| `mcp.server` | string, `content` | The eMCP server that gets the tools. |
| `reconcile.pending_after_minutes` | int 1-10080, `60` | A price change still pending this long after its time is read back from the provider. |
| `reconcile.every_minutes` | int 1-10080, `60` | At most one such read per subscription in this many minutes. |

## Manager permissions

Set per role in the manager. Administrator gets all three on install.

| Permission | Meaning |
| --- | --- |
| `subscriptions_view` | See plans, subscribers, history, payments and mails. |
| `subscriptions_manage` | Reserved for changes other than refunds. It enables nothing yet. |
| `subscriptions_refund` | Refund a period. A refund also needs the aFina permission `afina_refund`. |

The role Membership manager has `subscriptions_view` and the aFina view permission, and cannot refund.

## Kernel options this package reads

`cms.settings.aFina.finance.refund_bank_days` (default 10) sets the bank delay shown in refund mails. It is an aFina option; see [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md). The package also adds its consumers to `cms.settings.aFina.minimisation.recipients` itself; do not set that for it.

# aFinaSubscriptions

aFinaSubscriptions helps Evolution CMS shop owners sell memberships and recurring plans without writing billing code, by keeping each subscription's state, turning every paid period into an order and publishing the member's level and allowances through [aFina](https://github.com/elcreator/aFina)'s recurring payments API.

Plans and membership levels are listed in config. Payment providers are reached only through aFina (K48). The package never charges anyone itself: it publishes a level, and the consuming package decides what that level unlocks.

## Features

- **Subscription state.** Plans, levels, billing periods, cancellations: [States](docs/states.md).
- **Orders per period.** One order for every paid billing period: [Billing periods](docs/states.md#billing-periods).
- **Levels and allowances.** `MembershipLevelChanged`, `AllowanceGranted` and `AllowanceRevoked` for other packages: [Events](docs/events.md).
- **Manager module.** Plans, subscribers, member history and refunds of a period through aFina: [Manager module](docs/manager.md).
- **Mails.** Failed payments, cancellations and withdrawal consent: [Mails](docs/manager.md#mails).
- **Consumer withdrawal.** Pro-rata refund request and consent evidence: [Commands and withdrawal](docs/commands.md).
- **AI agents.** Subscription tools through eMCP: [MCP tools](docs/mcp.md).

## Requirements

- PHP 8.3 or newer, Evolution CMS 3.5.9 or newer, and the aFina kernel with K48 (`RecurringPayments`, `SubscriptionInvoices`, the subscription event contract).
- An aFina payment connection whose provider implements `RecurringProvider`.
- Optional: sCommerce (PHP 8.4) for the period orders; they are marked as delivered electronically with an aFina that has electronic delivery (later than 0.1.80). Without sCommerce, the periods are kept in this package's own table and allocated under `commerce_source = subscriptions`.

## Install

```sh
cd core
php artisan package:installrequire elcreator/afinasubscriptions "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

## Quick start

Put the settings under `cms.settings.aFinaSubscriptions`; the package has no built-in levels, plans, VAT rate or provider.

```php
'levels' => ['silver', 'gold'],              // lowest first
'plans' => [
    'silver-monthly' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 690, 'currency' => 'EUR',
        'sku' => 'SUB-SILVER-MONTHLY', 'price_refs' => ['live' => '...', 'test' => '...']],
],
```

Every key is documented in [docs/configuration.md](docs/configuration.md) and `config/aFinaSubscriptions.php`.

## Turning the package off

Set `AFINASUBSCRIPTIONS_ENABLED=false` (config key `enabled`), for example on a staging copy of the site. The package then registers nothing in the core: no event consumers, no tick schedule or command, no Manager module, no MCP tools, no consent mail listener; checkout is refused. Migrations, the published config and language files stay. Only the data-subject listener stays registered: aFina's `afina:subject:find|export|erase` still find, export and erase the subscriptions the package stores (see [Data subjects](docs/privacy.md)).

Events published while the package is off are not queued for it and do not arrive after it is switched on again. To stop only for a while, pause the package consumer in the Manager (Deliveries): the queue then keeps growing and is delivered after the resume.

## Documentation

- [Configuration](docs/configuration.md)
- [Commands and withdrawal](docs/commands.md)
- [States and billing periods](docs/states.md)
- [Manager module, refunds and mails](docs/manager.md)
- [MCP tools](docs/mcp.md)
- [Events](docs/events.md)
- [Data subjects: find, export, erase](docs/privacy.md)
- [Scheduler](docs/scheduler.md)
- [Tests](docs/development.md)
- [Legal basis](docs/legal-basis.md)

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).

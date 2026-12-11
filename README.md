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
- Optional: sCommerce (PHP 8.4) for the period orders. Without it, the periods are kept in this package's own table and allocated under `commerce_source = subscriptions`.

## Install

```sh
composer require elcreator/afinasubscriptions
php artisan migrate
```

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

## Documentation

- [Configuration](docs/configuration.md)
- [Commands and withdrawal](docs/commands.md)
- [States and billing periods](docs/states.md)
- [Manager module, refunds and mails](docs/manager.md)
- [MCP tools](docs/mcp.md)
- [Events](docs/events.md)
- [Scheduler](docs/scheduler.md)
- [Tests](docs/development.md)
- [Legal basis](docs/legal-basis.md)

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).

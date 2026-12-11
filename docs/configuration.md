# Configuration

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
'tax' => ['rate_bp' => 2300],                 // e.g. 23 % (LB-SK-VAT-27-1); prices include it
'withdrawal' => ['period_days' => 14, 'text_version' => '2026-12'],  // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
```

Each plan's provider price is looked up in two places, in this order:

1. the aFina mapping `plan_price` for that connection, with the plan code as the key;
2. `price_refs[environment]` in the plan's config.

An incoming price is matched back to its plan the same way. If no plan has that price, or two plans do, nothing is granted: the subscription is flagged `unknown_price` for attention.

An invalid plan config makes the consumer fail permanently with `CONFIG_INVALID`, listing every problem at once.

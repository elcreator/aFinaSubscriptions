<?php

/**
 * aFinaSubscriptions defaults, merged under `cms.settings.aFinaSubscriptions`. No level or plan is built in:
 * a site lists its own. Credentials never go here: the payment connection holds them in aFina.
 */
return [
    // Off: no consumer, schedule, manager module or MCP tool; checkout is refused. Set AFINASUBSCRIPTIONS_ENABLED=false on a staging copy.
    'enabled' => (bool) env('AFINASUBSCRIPTIONS_ENABLED', true),

    // Membership levels a plan can grant, lowest first. Any number, any codes, e.g. ['silver', 'gold'].
    // The order decides upgrade (now) against downgrade (at the period end).
    'levels' => [],

    // Plans by code (lowercase letters, digits, `.`, `_`, `-`). Example:
    // 'silver-monthly' => [
    //     'level' => 'silver',
    //     'interval' => 'month',            // month or year
    //     'amount_minor' => 690,            // price including tax, in minor units of `currency`
    //     'currency' => 'EUR',
    //     'sku' => 'SUB-SILVER-MONTHLY',    // the virtual line of each period's order
    //     'title' => 'Silver, monthly',
    //     'product_id' => 0,                // optional sCommerce product of that SKU
    //     'price_refs' => ['live' => 'price_...', 'test' => 'price_...'],  // used when no aFina mapping `plan_price` exists
    //     'allowances' => ['downloads' => 1],                              // granted per paid period (AllowanceGranted)
    //     'electronic' => true,             // false: the plan is shipped goods or a service done on site
    // ],
    'plans' => [],

    // The aFina payment connection (id) new subscriptions are opened on, per environment.
    'connections' => [
        'live' => null,
        'test' => null,
    ],

    // Days of access kept after a renewal fails, counted from the first failed attempt.
    'grace_days' => 7,

    // Hours of access kept after a paid period ends while the provider reports the subscription active and its
    // renewal invoice is not paid yet. A renewal that arrived and was not accepted ends access at the period end.
    'renewal_wait_hours' => 24,

    'upgrade' => [
        // paid: the higher level only once the upgrade's prorated invoice is settled; immediate: as soon as the
        // provider reports the new price. A lower level always applies as soon as the provider reports it.
        'grant_on' => 'paid',
    ],

    'checkout' => [
        // An open checkout blocks another one for the same member until it links a subscription or expires.
        'ttl_minutes' => 1440,
    ],

    // Right of withdrawal (legal basis in docs/legal-basis.md). The checkout box (lang withdrawal_text_<mode>) is
    // required. Raise text_version whenever the text changes; a checkout with another version is refused.
    'withdrawal' => [
        // service (default): a subscription is a digital service (LB-EU-DCD-2, LB-CJEU-C-234-25; in doubt the
        // service rules apply, LB-EU-COM-2021-GUIDANCE). The box requests access at once; the consumer may still
        // withdraw within period_days of the contract and pays for the part provided (LB-EU-CRD-14-3,
        // LB-SK-CONSUMER-21-5, LB-SK-CONSUMER-17-10), losing the right only after full performance
        // (LB-EU-CRD-16-A, LB-SK-CONSUMER-19-1-A). Renewals open no new window (LB-CJEU-C-565-22).
        // content: the box waives the right once access starts (LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M); for
        // offers of stable, specified content only.
        'subscription_mode' => 'service',
        // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
        'period_days' => 14,
        // A last day that is a Saturday, a Sunday or a public holiday in the seller's or the buyer's country moves on to
        // the next working day in both (LB-EU-REG-1182-3-4). The seller's country as two letters, e.g. 'AT'. Null: not
        // set, only weekends and the buyer's holidays count, and the module warns.
        'seller_country' => null,
        // Public holidays by country, added to the built-in lists of SK and CZ (LB-SK-HOLIDAYS, LB-CZ-HOLIDAYS):
        // 'MM-DD' every year, 'YYYY-MM-DD' once, 'easter-2' or 'easter+1' by Easter Sunday. Example:
        // 'AT' => ['01-01', '01-06', 'easter+1', '05-01', '2027-05-06'],
        // List every holiday of your country: see docs/configuration.md.
        'holidays' => [],
        'text_version' => '1',
        // Years consent evidence is kept after the subscription ended, then purged by afsub:tick. 3 is the
        // general limitation period in Slovakia (LB-SK-CIVIL-101): set the one of your country. Only
        // minimal data is kept (LB-EU-GDPR-5-1-CE). Accounting documents are the shop's orders, kept by the
        // shop (LB-SK-ACCOUNTING-35-3-C).
        'retention_years' => 3,
    ],

    // Tax of the period orders: the rate in basis points (2300 = 23 %, e.g. the basic rate in Slovakia:
    // LB-SK-VAT-27-1), null for none. Plan prices include it.
    'tax' => [
        'rate_bp' => null,
        'code' => null,
    ],

    // Also grant allowances on a paid price change (`update`, e.g. monthly to yearly), not only on a new or renewed period.
    'allowances_on_update' => false,

    'orders' => [
        // auto: sCommerce when it is installed (PHP 8.4), else period records of this package. Or scommerce, records.
        'writer' => 'auto',
        // aFina method code of the subscription connection in sCommerce (payment_info.method), e.g. card.
        'method_code' => 'card',
    ],

    // Mails to members, sent with the site's mail settings, through aFina when it can (docs/manager.md), each once.
    'mails' => [
        // Off: no mail at all. member and operator switch the mails to members and the operator alerts apart.
        'enabled' => true,
        'member' => true,
        'operator' => true,
        // Days after the first failed renewal attempt on which the member is told to pay; after missed ticks only
        // the latest due day goes out. [] sends none.
        'dunning_days' => [0, 3],
        // The member's account page, linked from the mails (absolute URL); empty for none.
        'account_url' => '',
        // Who is told when a refund or a provider cancel failed after access ended (one mail per failed attempt,
        // linking the member page). Empty: the site's sender address (emailsender).
        'operator_email' => '',
        // The manager's absolute URL for that link, e.g. https://example.com/manager/. Set it: the tick runs from
        // cron, where the site's own manager URL may name localhost.
        'manager_url' => '',
    ],

    // The Subscriptions module in the manager (Plans, Subscribers, member history, refunds).
    'manager' => [
        'enabled' => true,
    ],

    // Tools for AI agents through eMCP, when it is installed: subscriptions.health, subscriptions.member and the
    // destructive subscriptions.refund and subscriptions.retry (need the mcp:destructive scope).
    'mcp' => [
        'enabled' => true,
        'server' => 'content',
    ],

    'reconcile' => [
        // A scheduled price change still pending this long after its time is read back from the provider.
        'pending_after_minutes' => 60,
        // At most one such read per subscription in this many minutes.
        'every_minutes' => 60,
    ],
];

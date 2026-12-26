<?php

namespace Elcreator\aFinaSubscriptions;

/** The package settings other than plans, read once from config with safe bounds. */
final readonly class Settings
{
    public const WRITERS = ['auto', 'scommerce', 'records'];
    /** paid: a new level only once its invoice is settled; immediate: as soon as the provider reports the new price. */
    public const GRANT_ON = ['paid', 'immediate'];
    /** Withdrawal rules of a subscription: service (default, LB-CJEU-C-234-25) or content (a waiver, LB-EU-CRD-16-M). */
    public const MODES = ['service', 'content'];

    /** @param array<string, ?string> $connections connection id per environment */
    public function __construct(
        public bool $enabled = true,
        public array $connections = [],
        public int $graceDays = 7,
        public int $withdrawalDays = 14, // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
        public string $withdrawalTextVersion = '1',
        public ?int $taxRateBp = null,
        public ?string $taxCode = null,
        public bool $allowancesOnUpdate = false,
        public string $writer = 'auto',
        public string $methodCode = 'card',
        public int $pendingAfterMinutes = 60,
        public int $reconcileEveryMinutes = 60,
        public string $grantOn = 'paid',
        public int $renewalWaitHours = 24,
        public int $checkoutTtlMinutes = 1440,
        public string $subscriptionMode = 'service',
        public int $retentionYears = 3, // LB-SK-CIVIL-101
        public bool $mailsEnabled = true,
        public bool $memberMails = true,
        public bool $operatorMails = true,
        public array $dunningDays = [0, 3],
        public string $accountUrl = '',
        public string $operatorEmail = '',
        public string $managerUrl = '',
        public ?string $sellerCountry = null,
        public array $holidays = [],
    ) {
    }

    /** @param array<string, mixed> $config `cms.settings.aFinaSubscriptions` */
    public static function fromConfig(array $config): self
    {
        $int = static fn (mixed $v, int $default, int $min, int $max): int => is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
        $connections = [];

        foreach (['live', 'test'] as $environment) {
            $id = $config['connections'][$environment] ?? null;
            $connections[$environment] = is_string($id) && trim($id) !== '' ? trim($id) : null;
        }

        $rate = $config['tax']['rate_bp'] ?? null;
        $code = $config['tax']['code'] ?? null;
        $writer = (string) ($config['orders']['writer'] ?? 'auto');
        $method = (string) ($config['orders']['method_code'] ?? 'card');
        $version = trim((string) ($config['withdrawal']['text_version'] ?? '1'));
        $grantOn = $config['upgrade']['grant_on'] ?? 'paid';
        $days = $config['mails']['dunning_days'] ?? [0, 3];
        $days = is_array($days) ? array_values(array_unique(array_map('intval', array_filter($days, static fn ($d) => is_numeric($d) && $d >= 0 && $d <= 90)))) : [0, 3];
        sort($days);
        $account = trim((string) ($config['mails']['account_url'] ?? ''));
        $operator = trim((string) ($config['mails']['operator_email'] ?? ''));
        $manager = trim((string) ($config['mails']['manager_url'] ?? ''));
        $seller = strtoupper(trim((string) ($config['withdrawal']['seller_country'] ?? '')));

        return new self(
            enabled: (bool) ($config['enabled'] ?? true),
            connections: $connections,
            graceDays: $int($config['grace_days'] ?? null, 7, 0, 90),
            withdrawalDays: $int($config['withdrawal']['period_days'] ?? null, 14, 0, 365), // LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1
            withdrawalTextVersion: $version !== '' ? substr($version, 0, 32) : '1',
            taxRateBp: is_int($rate) && $rate >= 0 && $rate <= 10000 ? $rate : null,
            taxCode: is_string($code) && trim($code) !== '' ? substr(trim($code), 0, 32) : null,
            allowancesOnUpdate: (bool) ($config['allowances_on_update'] ?? false),
            writer: in_array($writer, self::WRITERS, true) ? $writer : 'auto',
            methodCode: preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $method) ? $method : 'card',
            pendingAfterMinutes: $int($config['reconcile']['pending_after_minutes'] ?? null, 60, 1, 10080),
            reconcileEveryMinutes: $int($config['reconcile']['every_minutes'] ?? null, 60, 1, 10080),
            // Anything but `immediate` waits for the payment.
            grantOn: $grantOn === 'immediate' ? 'immediate' : 'paid',
            renewalWaitHours: $int($config['renewal_wait_hours'] ?? null, 24, 0, 168),
            checkoutTtlMinutes: $int($config['checkout']['ttl_minutes'] ?? null, 1440, 5, 10080),
            // Anything but `content` keeps the service rules, which keep the consumer's right (LB-EU-COM-2021-GUIDANCE).
            subscriptionMode: ($config['withdrawal']['subscription_mode'] ?? 'service') === 'content' ? 'content' : 'service',
            retentionYears: $int($config['withdrawal']['retention_years'] ?? null, 3, 1, 10),
            mailsEnabled: (bool) ($config['mails']['enabled'] ?? true),
            memberMails: (bool) ($config['mails']['member'] ?? true),
            operatorMails: (bool) ($config['mails']['operator'] ?? true),
            dunningDays: $days,
            accountUrl: preg_match('#^https?://#i', $account) ? substr($account, 0, 255) : '',
            operatorEmail: filter_var($operator, FILTER_VALIDATE_EMAIL) ? $operator : '',
            managerUrl: preg_match('#^https?://#i', $manager) ? rtrim(substr($manager, 0, 255), '/') . '/' : '',
            sellerCountry: preg_match('/^[A-Z]{2}$/D', $seller) ? $seller : null,
            holidays: (array) ($config['withdrawal']['holidays'] ?? []),
        );
    }

    public function connectionFor(string $environment): ?string
    {
        return $this->connections[$environment] ?? null;
    }
}

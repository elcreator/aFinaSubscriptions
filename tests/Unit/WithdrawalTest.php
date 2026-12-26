<?php

use Elcreator\aFinaSubscriptions\Ticker;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
    AfsubTestCore::$config['site_timezone'] = 'Europe/Bratislava';
});

function afsubWindow(): WithdrawalWindow
{
    return Illuminate\Container\Container::getInstance()->make(WithdrawalWindow::class);
}

it('opens the service-mode window at the conclusion of the contract for the recorded period', function () {
    $pending = afsubCheckout();

    expect(afsubWindow()->state($pending))->toMatchArray(['mode' => 'service', 'open' => false, 'reason' => 'not_concluded']);

    $uuid = $pending;
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();

    expect(afsubWindow()->state($uuid))->toBe(['mode' => 'service', 'concluded_at' => AFSUB_PERIOD_START, 'closes_at' => '2026-12-21T23:00:00.000Z',
        'last_day' => '2026-12-21', 'zone' => 'Europe/Bratislava', 'open' => true, 'reason' => 'open'])
        ->and(afsubWindow()->state($uuid, '2026-12-21T22:59:59.999Z')['open'])->toBeTrue()
        ->and(afsubWindow()->state($uuid, '2026-12-21T23:00:00.000Z'))->toMatchArray(['open' => false, 'reason' => 'expired'])
        ->and(DB::table('afsub_consents')->value('mode'))->toBe('service')
        ->and(afsubWindow()->state('00000000-0000-0000-0000-000000000000'))->toBeNull();
});

it('works out what the consumer owes for the first period pro rata temporis, and nothing once the window closed', function () {
    $uuid = afsubActive();
    $period = DB::table('afsub_periods')->first();

    expect(afsubWindow()->proRata($uuid, '2026-12-09T09:59:00.000Z'))->toBe([
        'period_id' => $period->uuid, 'order_source' => 'subscriptions', 'order_id' => $period->uuid, 'currency' => 'EUR',
        'amount_minor' => 690, 'charge_minor' => 67, 'refund_minor' => 623, 'used_seconds' => 3 * 86400, 'total_seconds' => 31 * 86400,
    ])
        ->and(afsubWindow()->proRata($uuid, AFSUB_PERIOD_START))->toMatchArray(['charge_minor' => 0, 'refund_minor' => 690])
        ->and(afsubWindow()->proRata($uuid, '2026-12-06T09:00:00.000Z'))->toBeNull()
        ->and(afsubWindow()->state($uuid, '2026-12-06T09:58:59.999Z'))->toMatchArray(['open' => false, 'reason' => 'before_conclusion'])
        ->and(afsubWindow()->proRata($uuid, '2026-12-21T23:00:00.000Z'))->toBeNull()
        ->and(afsubWindow()->proRata($uuid, 'yesterday'))->toBeNull();
});

it('opens no new window on a renewal or a plan change', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-10 00:01:00');
    afsubWebhook('evt_in_up', 'invoice.paid', afsubInvoice('in_up', $uuid, ['billing_reason' => 'update', 'amount_minor' => 300,
        'period_start' => '2026-12-10T00:00:00.000Z', 'occurred_at' => '2026-12-10T00:00:10.000Z']));
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();

    expect(DB::table('afsub_periods')->where('status', 'allocated')->count())->toBe(3)
        ->and(afsubWindow()->state($uuid))->toMatchArray(['concluded_at' => AFSUB_PERIOD_START, 'closes_at' => '2026-12-21T23:00:00.000Z',
            'open' => false, 'reason' => 'expired'])
        ->and(afsubWindow()->proRata($uuid, '2027-01-07T09:59:00.000Z'))->toBeNull();
});

it('links the consent to the initial period order even when a renewal is settled first', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2026-12-06T09:59:40.000Z']));
    afsubDeliver();
    $afterRenewal = DB::table('afsub_consents')->value('order_id');

    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();
    $periods = DB::table('afsub_periods')->pluck('order_id', 'invoice_ref');

    expect($periods->filter()->count())->toBe(2)
        ->and($afterRenewal)->toBeNull()
        ->and(DB::table('afsub_consents')->value('order_id'))->toBe($periods['in_1'])
        ->and($periods['in_1'])->not->toBe($periods['in_2']);
});

it('sends no confirmation before the initial period has its order, even when a renewal started access', function () {
    $seen = [];
    $this->app['events']->listen(Consents::RECORDED_EVENT, function (array $payload) use (&$seen) {
        $seen[] = $payload;
    });

    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2026-12-06T09:59:40.000Z']));
    afsubDeliver();
    $tick = $this->app->make(Ticker::class)->run();
    $waiting = count($seen);

    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();

    expect($waiting)->toBe(0)
        ->and($tick['unannounced'])->toBe(1)
        ->and($seen)->toHaveCount(1)
        ->and($seen[0]['order_id'])->toBe(DB::table('afsub_periods')->where('invoice_ref', 'in_1')->value('order_id'));
});

it('keeps the waiver of content mode: no window and nothing to work out', function () {
    $this->app = afsubBoot(['withdrawal' => ['subscription_mode' => 'content', 'period_days' => 14, 'text_version' => '2026-12']]);
    $uuid = afsubActive();

    expect(afsubWindow()->state($uuid))->toMatchArray(['mode' => 'content', 'concluded_at' => AFSUB_PERIOD_START, 'open' => false, 'reason' => 'waived'])
        ->and(afsubWindow()->proRata($uuid, '2026-12-07T09:59:00.000Z'))->toBeNull()
        ->and(DB::table('afsub_consents')->value('mode'))->toBe('content')
        ->and(afsubRefusal(fn () => afsubSubscriptions()->checkout(43, 'gold-monthly', 'test', afsubConsent(false),
            'https://site.example.test/ok', 'https://site.example.test/no', 'x', afsubAddress())))->toBe('withdrawal_consent_required');
});

it('hands the confirmation data to listeners once, when access starts', function () {
    $seen = [];
    $this->app['events']->listen(Consents::RECORDED_EVENT, function (array $payload) use (&$seen) {
        $seen[] = $payload;
    });

    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubDeliver();
    $before = count($seen);
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();
    $tick = $this->app->make(Ticker::class)->run();
    $period = DB::table('afsub_periods')->orderBy('id')->first();

    expect($before)->toBe(0)
        ->and($seen)->toHaveCount(1)
        ->and($seen[0])->toBe([
            'subscription_id' => $uuid, 'environment' => 'test', 'local_user_id' => '42', 'plan_code' => 'silver-monthly', 'mode' => 'service',
            'text_key' => 'aFinaSubscriptions::global.withdrawal_text_service', 'text_replace' => ['days' => 14], 'text_version' => '2026-12',
            'accepted_at' => '2026-12-06T09:58:00.000Z', 'period_days' => 14, 'order_source' => 'subscriptions', 'order_id' => $period->uuid,
        ])
        ->and($tick['announced'])->toBe(0)
        ->and(trans($seen[0]['text_key'], $seen[0]['text_replace']))->toContain('within 14 days');
});

it('purges consent evidence only after the retention years have passed since the end', function () {
    $ended = afsubActive();
    afsubSubscriptions()->cancel($ended, true, 'u');
    afsubDeliver();
    afsubAt('2027-01-06 10:00:00');
    $ticker = $this->app->make(Ticker::class);
    $ticker->run();
    // A checkout never concluded, by another member.
    afsubAt('2027-01-06 10:01:00');
    $abandoned = afsubSubscriptions()->checkout(43, 'silver-monthly', 'test', afsubConsent(true, '2026-12', '2027-01-06T10:00:00.000Z'),
        'https://site.example.test/ok', 'https://site.example.test/no', 'f', afsubAddress())->subscriptionId;

    afsubAt('2030-01-06 09:58:00');
    $early = $ticker->run()['purged'];
    afsubAt('2030-01-06 10:00:00');
    $due = $ticker->run()['purged'];
    $left = DB::table('afsub_consents')->pluck('subscription_id')->all();
    afsubAt('2030-01-06 10:01:00');
    $later = $ticker->run()['purged'];

    expect(afsubRow($ended)->ended_at)->toBe(AFSUB_PERIOD_END)
        ->and([$early, $due, $later])->toBe([0, 1, 1])
        ->and($left)->toBe([(int) afsubRow($abandoned)->id])
        ->and(DB::table('afsub_consents')->count())->toBe(0)
        ->and(DB::table('afsub_subscriptions')->count())->toBe(2);
});

it('keeps consent evidence of a live subscription however old', function () {
    $this->app = afsubBoot(['withdrawal' => ['retention_years' => 1, 'period_days' => 14, 'text_version' => '2026-12']]);
    afsubActive();
    afsubAt('2031-01-01 00:00:00');

    expect(Illuminate\Container\Container::getInstance()->make(Consents::class)->purge('2030-01-01T00:00:00.000Z'))->toBe(0)
        ->and(DB::table('afsub_consents')->count())->toBe(1);
});

it('keeps the confirmation pending while nobody listens, and retries it after a process stopped between the claim and the fire', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();
    $ticker = $this->app->make(Ticker::class);
    $unheard = $ticker->run();
    $waiting = DB::table('afsub_consents')->first();

    $seen = [];
    $this->app['events']->listen(Consents::RECORDED_EVENT, function (array $payload) use (&$seen) {
        $seen[] = $payload['subscription_id'];
    });
    // The process stops right after its claim is written, before any listener ran.
    $stop = true;
    DB::connection()->listen(function ($query) use (&$stop) {
        if ($stop && str_starts_with($query->sql, 'update "afsub_consents"') && str_contains($query->sql, 'announce_attempts')) {
            $stop = false;

            throw new RuntimeException('process stopped');
        }
    });
    $stopped = afsubCaught(fn () => $this->app->make(Consents::class)->announce());
    $claimed = DB::table('afsub_consents')->first();
    afsubAt('2026-12-06 10:09:59');
    $leased = $ticker->run();
    afsubAt('2026-12-06 10:10:00');
    $retried = $ticker->run();
    $again = $ticker->run();

    expect([$unheard['announced'], $unheard['unannounced']])->toBe([0, 1])
        ->and($waiting)->toMatchObject(['announce_due_at' => '2026-12-06T10:00:00.000Z', 'announced_at' => null, 'announce_attempts' => 0,
            'announce_error' => 'no_listener'])
        ->and($stopped->getMessage())->toBe('process stopped')
        ->and($claimed)->toMatchObject(['announced_at' => null, 'announce_attempts' => 1, 'announce_lease_until' => '2026-12-06T10:10:00.000Z'])
        ->and([$leased['announced'], $leased['unannounced']])->toBe([0, 1])
        ->and([$retried['announced'], $retried['unannounced']])->toBe([1, 0])
        ->and($again['announced'])->toBe(0)
        ->and($seen)->toBe([$uuid])
        ->and(DB::table('afsub_consents')->first())->toMatchObject(['announced_at' => '2026-12-06T10:10:00.000Z', 'announce_attempts' => 2,
            'announce_lease_until' => null, 'announce_error' => null]);
});

it('keeps a confirmation whose listener failed pending and visible, and retries it after a back-off', function () {
    $warnings = [];
    $this->app->instance(Psr\Log\LoggerInterface::class, new class ($warnings) extends Psr\Log\AbstractLogger {
        public function __construct(private array &$lines)
        {
        }

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = [$level, (string) $message];
        }
    });
    $fail = true;
    $calls = 0;
    $this->app['events']->listen(Consents::RECORDED_EVENT, function () use (&$fail, &$calls) {
        $calls++;

        if ($fail) {
            throw new RuntimeException('mail server down');
        }
    });

    afsubActive();
    $failed = DB::table('afsub_consents')->first();
    $ticker = $this->app->make(Ticker::class);
    afsubAt('2026-12-06 10:00:59');
    $early = $ticker->run();
    afsubAt('2026-12-06 10:01:00');
    $second = $ticker->run();
    $fail = false;
    afsubAt('2026-12-06 10:03:00');
    $third = $ticker->run();

    expect($failed)->toMatchObject(['announced_at' => null, 'announce_attempts' => 1, 'announce_error' => 'RuntimeException',
        'announce_lease_until' => '2026-12-06T10:01:00.000Z'])
        ->and([$early['announced'], $early['unannounced']])->toBe([0, 1])
        ->and([$second['announced'], $second['unannounced']])->toBe([0, 1])
        ->and([$third['announced'], $third['unannounced']])->toBe([1, 0])
        ->and($calls)->toBe(3)
        ->and(DB::table('afsub_consents')->first())->toMatchObject(['announced_at' => '2026-12-06T10:03:00.000Z', 'announce_attempts' => 3,
            'announce_error' => null])
        ->and($warnings)->toHaveCount(2)
        ->and($warnings[0])->toBe(['warning', 'aFinaSubscriptions: 1 consent confirmation(s) not delivered yet; see afsub_consents.announce_error.']);
});

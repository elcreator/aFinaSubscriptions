<?php

use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Illuminate\Container\Container;

beforeEach(function () {
    $this->app = afsubBoot();
    $this->app->instance(Recipients::class, new class implements Recipients {
        public function email(string $environment, string $userId): ?string
        {
            return 'jane.doe' . $userId . '@example.test';
        }
    });
});

function afsubReads(): Reads
{
    return Container::getInstance()->make(Reads::class);
}

it('lists the plans from config with their provider price per environment', function () {
    afsubActive();
    $plans = collect(afsubReads()->plans())->keyBy('code');

    expect($plans->keys()->all())->toBe(['silver-monthly', 'silver-yearly', 'gold-monthly'])
        ->and($plans['silver-monthly'])->toMatchArray(['title' => 'Silver, monthly', 'level' => 'silver', 'interval' => 'month', 'amount_minor' => 690,
            'currency' => 'EUR', 'sku' => 'SUB-SILVER-MONTHLY', 'price_refs' => ['live' => 'price_silver_m_live', 'test' => 'price_silver_m'],
            'allowances' => ['downloads' => 1], 'subscribers' => 1])
        ->and($plans['silver-yearly']['interval'])->toBe('year')
        ->and($plans['silver-yearly']['price_refs'])->toBe(['live' => null, 'test' => 'price_silver_y']);
});

it('lists subscribers by status with a masked e-mail and their period and grace', function () {
    afsubActive();
    afsubCheckout('gold-monthly', 43, 'form-43'); // never linked: not a subscriber yet
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState(afsubRowByUser(42)->uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();

    $all = afsubReads()->subscribers();
    $pastDue = afsubReads()->subscribers(['status' => 'past_due']);
    $active = afsubReads()->subscribers(['status' => 'active']);

    expect($all['total'])->toBe(1)
        ->and($pastDue['rows'][0])->toMatchArray(['user_id' => '42', 'email' => 'j***@e***.test', 'plan' => 'silver-monthly', 'status' => 'past_due',
            'level' => 'silver', 'current_period_end' => '2027-02-06T09:59:00.000Z', 'grace_until' => '2027-01-13T09:59:10.000Z'])
        ->and($active['total'])->toBe(0)
        ->and(json_encode($all))->not->toContain('jane.doe')->not->toContain('cus_1')->not->toContain('sub_1');
});

function afsubRowByUser(int $user): object
{
    return Illuminate\Support\Facades\DB::table('afsub_subscriptions')->where('local_user_id', (string) $user)->first();
}

it('tells one member history: subscribed, renewed, failed, recovered, upgraded, refunded', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_fail_1', 'invoice.payment_failed', ['payment_id' => 'pi_in_2', 'invoice_id' => 'in_2', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-01-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T09:59:00.000Z']);
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-01-07 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-07T09:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-07T09:59:10.000Z']));
    afsubWebhook('evt_sub_4', 'subscription.updated', afsubState($uuid, ['price' => 'price_gold_m', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-07T09:59:20.000Z']));
    afsubDeliver();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_refund', 'afina_refund'];
    afsubMock()->subscriptions['sub_1'] = new Elcreator\aFina\Finance\Data\SubscriptionState('sub_1', 'active', '2027-01-07T09:59:20.000Z', 'prod_gold',
        'price_gold_m', AFSUB_PERIOD_END, '2027-02-06T09:59:00.000Z', false, null, null, 'cus_1', $uuid);
    Container::getInstance()->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class)->endNow($uuid, 'Goodwill');

    $member = afsubReads()->member($uuid);
    $kinds = array_map(static fn ($e) => $e['kind'] . ($e['detail']['to'] ?? $e['detail']['billing_reason'] ?? ''), $member['timeline']);

    expect($kinds)->toBe(['opened', 'paidcreate', 'statusactive', 'failed', 'statuspast_due', 'paidcycle', 'statusactive', 'plangold-monthly', 'refund',
        'revokedrefunded', 'statusended'])
        ->and($member['status'])->toBe('ended')
        ->and($member['revoke_reason'])->toBe('refunded')
        ->and($member['paid_periods'])->toHaveCount(2)
        ->and($member['paid_periods'][1]['refunds'][0])->toMatchArray(['status' => 'confirmed', 'amount_minor' => 690, 'origin' => 'afina'])
        ->and($member['paid_periods'][1]['package_refund'])->toMatchArray(['kind' => 'end_now', 'reason' => 'Goodwill', 'actor' => 'manager:1'])
        ->and($member['paid_periods'][0]['refunds'])->toBe([])
        ->and($member['withdrawal'])->toMatchArray(['mode' => 'service', 'open' => false])
        ->and(afsubReads()->member('00000000-0000-0000-0000-000000000000'))->toBeNull();
});

it('reports past-due and expiring subscriptions and what waits for an operator', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubAt('2027-01-01 10:00:00');

    $health = afsubReads()->health();
    $later = afsubReads()->health(3);

    expect($health['counts'])->toBe(['canceled' => 1])
        ->and($health['expiring'][0])->toMatchArray(['id' => $uuid, 'status' => 'canceled', 'access_until' => AFSUB_PERIOD_END])
        ->and($health['past_due'])->toBe([])
        ->and($later['expiring'])->toBe([])
        ->and($health)->toHaveKeys(['unannounced_consents', 'failing_mails', 'open_refunds']);
});

it('lists a subscription in grace as expiring at its grace end, ordered with the canceled ones', function () {
    $canceled = afsubActive();
    afsubSubscriptions()->cancel($canceled, true, 'u');
    afsubDeliver();
    $copy = (array) afsubRow($canceled);
    unset($copy['id']);
    Illuminate\Support\Facades\DB::table('afsub_subscriptions')->insert(array_merge($copy, ['uuid' => 'aaaaaaaa-0000-4000-8000-000000000001',
        'subscription_ref' => 'sub_grace', 'intent_key' => 'grace', 'status' => 'grace', 'grace_until' => '2027-01-03T10:00:00.000Z']));
    Illuminate\Support\Facades\DB::table('afsub_subscriptions')->insert(array_merge($copy, ['uuid' => 'aaaaaaaa-0000-4000-8000-000000000002',
        'subscription_ref' => 'sub_grace_later', 'intent_key' => 'grace_later', 'status' => 'grace', 'grace_until' => '2027-02-03T10:00:00.000Z']));
    afsubAt('2027-01-01 10:00:00');

    $expiring = afsubReads()->health()['expiring'];

    expect(array_column($expiring, 'id'))->toBe(['aaaaaaaa-0000-4000-8000-000000000001', $canceled])
        ->and($expiring[0])->toMatchArray(['status' => 'grace', 'access_until' => '2027-01-03T10:00:00.000Z']);
});

it('counts every open refund, not only the first page', function () {
    foreach (range(1, 66) as $i) {
        Illuminate\Support\Facades\DB::table('afsub_refunds')->insert(['uuid' => sprintf('bbbbbbbb-0000-4000-8000-%012d', $i), 'subscription_id' => 1,
            'period_id' => $i, 'kind' => 'end_now', 'payment_id' => 'p' . $i, 'amount_minor' => 1, 'currency' => 'EUR', 'idempotency_key' => 'k' . $i,
            'reason' => 'r', 'actor_id' => 'manager:1', 'status' => $i % 6 === 0 ? 'confirmed' : 'intent']);
    }

    expect(afsubReads()->health()['open_refunds']['count'])->toBe(55);
});

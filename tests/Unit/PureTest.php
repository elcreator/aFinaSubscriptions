<?php

use Elcreator\aFinaSubscriptions\Events\AllowanceContract;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Elcreator\aFinaSubscriptions\Plans\InvalidPlanConfig;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Support\Amount;
use Elcreator\aFinaSubscriptions\State\Facts;
use Elcreator\aFinaSubscriptions\State\StateMachine;
use Elcreator\aFinaSubscriptions\Tax\TaxSplit;

const AFSUB_T = '2026-12-10T00:00:00.000Z';

it('builds levels and plans only from config and orders levels as listed', function () {
    $catalog = afsubCatalog();

    expect($catalog->levels())->toBe(['silver', 'gold'])
        ->and([$catalog->rank('silver'), $catalog->rank('gold'), $catalog->rank('platinum'), $catalog->rank(null)])->toBe([1, 2, 0, 0])
        ->and($catalog->get('gold-monthly')->amountMinor)->toBe(1490)
        ->and($catalog->get('silver-yearly')->months())->toBe(12)
        ->and($catalog->get('nope'))->toBeNull()
        ->and(PlanCatalog::fromConfig([], [])->all())->toBe([]);

    $renamed = PlanCatalog::fromConfig(['basic', 'pro', 'team'], ['pro-m' => ['level' => 'pro', 'interval' => 'month', 'amount_minor' => 0,
        'currency' => 'JPY', 'sku' => 'P']]);

    expect($renamed->rank('team'))->toBe(3)->and($renamed->get('pro-m')->title)->toBe('pro-m');
});

it('tells upgrades from downgrades by level, then length, then price', function () {
    $c = afsubCatalog();
    $silverM = $c->get('silver-monthly');
    $silverY = $c->get('silver-yearly');
    $gold = $c->get('gold-monthly');
    $twin = PlanCatalog::fromConfig(['silver'], ['a' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 690, 'currency' => 'EUR', 'sku' => 'A'],
        'b' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 690, 'currency' => 'EUR', 'sku' => 'B']]);

    expect($c->direction($silverM, $gold))->toBe(1)
        ->and($c->direction($gold, $silverY))->toBe(-1)
        ->and($c->direction($silverM, $silverY))->toBe(1)
        ->and($c->direction($silverY, $silverM))->toBe(-1)
        ->and($c->direction($gold, $gold))->toBe(0)
        ->and($twin->direction($twin->get('a'), $twin->get('b')))->toBe(-1);
});

it('reports every problem of a plan config at once', function () {
    $e = afsubCaught(fn () => PlanCatalog::fromConfig(['silver', 'silver', 'Gold'], [
        'ok' => ['level' => 'silver', 'interval' => 'month', 'amount_minor' => 100, 'currency' => 'EUR', 'sku' => 'OK'],
        'bad' => ['level' => 'bronze', 'interval' => 'week', 'amount_minor' => 1.5, 'currency' => 'EURO', 'sku' => '', 'product_id' => -1,
            'price_refs' => ['staging' => 'p'], 'allowances' => ['downloads' => 0, 'Big' => 2]],
        'Upper' => [],
        'scalar' => 'x',
    ]));

    expect($e)->toBeInstanceOf(InvalidPlanConfig::class)
        ->and($e->getMessage())->toStartWith('CONFIG_INVALID:')
        ->and(array_keys($e->problems))->toEqualCanonicalizing(['levels.1', 'levels.2', 'plans.bad.level', 'plans.bad.interval', 'plans.bad.amount_minor',
            'plans.bad.currency', 'plans.bad.sku', 'plans.bad.product_id', 'plans.bad.price_refs.staging', 'plans.bad.allowances.downloads',
            'plans.bad.allowances.Big', 'plans.Upper', 'plans.scalar']);
});

it('derives the local status from the provider facts and the clock', function (Facts $facts, string $now, string $status, ?string $deadline, ?string $endedAt) {
    $derived = StateMachine::derive($facts, $now);

    expect([$derived->status, $derived->deadline, $derived->endedAt])->toBe([$status, $deadline, $endedAt]);
})->with([
    'nothing yet' => [new Facts(null, false), AFSUB_T, 'incomplete', null, null],
    'provider incomplete' => [new Facts('incomplete', true), AFSUB_T, 'incomplete', null, null],
    'active but unpaid' => [new Facts('active', false), AFSUB_T, 'incomplete', null, null],
    'active and paid' => [new Facts('active', true), AFSUB_T, 'active', null, null],
    'active, paid through later' => [new Facts('active', true, paidThrough: '2026-12-11T00:00:00.000Z'), AFSUB_T, 'active', '2026-12-11T00:00:00.000Z', null],
    'active, paid through passed' => [new Facts('active', true, paidThrough: '2026-12-09T00:00:00.000Z'), AFSUB_T, 'ended', null, '2026-12-09T00:00:00.000Z'],
    'canceling, paid ends first' => [new Facts('active', true, true, '2027-01-06T09:59:00.000Z', paidThrough: '2026-12-11T00:00:00.000Z'), AFSUB_T, 'canceled',
        '2026-12-11T00:00:00.000Z', null],
    'canceled at period end, before' => [new Facts('active', true, true, '2027-01-06T09:59:00.000Z'), AFSUB_T, 'canceled', '2027-01-06T09:59:00.000Z', null],
    'canceled at period end, after' => [new Facts('active', true, true, '2027-01-06T09:59:00.000Z'), '2027-01-06T09:59:00.000Z', 'ended', null,
        '2027-01-06T09:59:00.000Z'],
    'canceled without an end' => [new Facts('active', true, true), AFSUB_T, 'canceled', null, null],
    'past due in grace' => [new Facts('past_due', true, graceUntil: '2026-12-13T00:00:00.000Z'), AFSUB_T, 'past_due', '2026-12-13T00:00:00.000Z', null],
    'past due, grace over' => [new Facts('past_due', true, graceUntil: '2026-12-09T00:00:00.000Z'), AFSUB_T, 'ended', null, '2026-12-09T00:00:00.000Z'],
    'past due without a window' => [new Facts('past_due', true, observedAt: '2026-12-08T00:00:00.000Z'), AFSUB_T, 'ended', null, '2026-12-08T00:00:00.000Z'],
    'past due never paid' => [new Facts('past_due', false, graceUntil: '2026-12-13T00:00:00.000Z'), AFSUB_T, 'incomplete', null, null],
    'provider gave up, site grace on' => [new Facts('canceled', true, pastDueSince: '2026-12-06T00:00:00.000Z', graceUntil: '2026-12-13T00:00:00.000Z',
        canceledAt: '2026-12-08T00:00:00.000Z'), AFSUB_T, 'grace', '2026-12-13T00:00:00.000Z', null],
    'provider gave up, site grace over' => [new Facts('canceled', true, pastDueSince: '2026-12-01T00:00:00.000Z', graceUntil: '2026-12-08T00:00:00.000Z',
        canceledAt: '2026-12-05T00:00:00.000Z'), AFSUB_T, 'ended', null, '2026-12-08T00:00:00.000Z'],
    'canceled now' => [new Facts('canceled', true, canceledAt: '2026-12-09T00:00:00.000Z'), AFSUB_T, 'ended', null, '2026-12-09T00:00:00.000Z'],
    'unknown provider status' => [new Facts('paused', true), AFSUB_T, 'incomplete', null, null],
    'revoked while active' => [new Facts('active', true, paidThrough: '2027-01-07T00:00:00.000Z', revokedAt: '2026-12-09T12:00:00.000Z'), AFSUB_T, 'ended',
        null, '2026-12-09T12:00:00.000Z'],
    'revoked in grace' => [new Facts('past_due', true, graceUntil: '2026-12-13T00:00:00.000Z', revokedAt: '2026-12-09T12:00:00.000Z'), AFSUB_T, 'ended',
        null, '2026-12-09T12:00:00.000Z'],
]);

it('splits a gross amount into net and tax in whole minor units', function (int $gross, int $rate, int $net, int $tax) {
    $split = TaxSplit::ofGross($gross, $rate);

    expect([$split->net, $split->tax, $split->net + $split->tax])->toBe([$net, $tax, $gross]);
})->with([
    [690, 2300, 561, 129],
    [1490, 2300, 1211, 279],
    [100, 2000, 83, 17],
    [0, 2300, 0, 0],
    [999, 0, 999, 0],
]);

it('accepts exactly the AllowanceGranted v1 shape its consumer reads', function () {
    $valid = ['allowance_id' => 'afsub:p:downloads', 'environment' => 'test', 'local_user_id' => '42', 'allowance' => 'downloads', 'quantity' => 1,
        'period_start' => '2026-12-06T09:59:00.000Z', 'period_end' => '2027-01-06T09:59:00.000+00:00'];

    expect(AllowanceContract::errors($valid))->toBe([])
        ->and(AllowanceContract::errors($valid + ['subscription_id' => 'u', 'plan_ref' => 'silver-monthly']))->toBe([])
        ->and(array_keys(AllowanceContract::errors(['allowance_id' => str_repeat('a', 129), 'environment' => 'prod', 'local_user_id' => '0',
            'allowance' => 'Downloads', 'quantity' => 1001, 'period_start' => '2026-12-06 09:59:00', 'period_end' => '2027-01-06T09:59:00.000Z',
            'extra' => 1])))->toBe(['/allowance_id', '/environment', '/local_user_id', '/allowance', '/quantity', '/period_start', '/extra'])
        ->and(array_keys(AllowanceContract::errors(['period_end' => '2026-12-06T09:59:00.000Z'] + $valid)))->toBe(['/period_end'])
        ->and(AllowanceContract::allowanceId('p', 'downloads'))->toBe('afsub:p:downloads');
});

it('refuses a MembershipLevelChanged that breaks its contract', function () {
    $valid = ['local_user_id' => '42', 'environment' => 'test', 'level' => 'gold', 'past_due' => false, 'reason' => 'upgraded', 'revision' => 2,
        'changed_at' => '2026-12-06T09:59:00.000Z'];

    expect(MembershipContract::errors($valid))->toBe([])
        ->and(MembershipContract::errors(['reason' => 'magic', 'revision' => 0] + $valid))->toHaveKeys(['/reason', '/revision'])
        ->and(MembershipContract::errors(array_diff_key($valid, ['past_due' => 1])))->toHaveKey('/past_due')
        ->and(fn () => MembershipContract::event(['reason' => 'magic'] + $valid))->toThrow(Elcreator\aFina\Events\InvalidEventException::class);
});

it('reads settings within safe bounds and fails closed on unknown values', function () {
    $s = Settings::fromConfig(['grace_days' => 400, 'withdrawal' => ['period_days' => 'x', 'text_version' => '  '], 'tax' => ['rate_bp' => 2300.0, 'code' => ' '],
        'orders' => ['method_code' => 'Card!'], 'connections' => ['test' => ' c1 ', 'live' => '']]);

    expect([$s->graceDays, $s->withdrawalDays, $s->withdrawalTextVersion, $s->taxRateBp, $s->taxCode, $s->methodCode])->toBe([90, 14, '1', null, null, 'card'])
        ->and([$s->connectionFor('test'), $s->connectionFor('live'), $s->connectionFor('staging')])->toBe(['c1', null, null])
        ->and([$s->grantOn, $s->renewalWaitHours, $s->checkoutTtlMinutes])->toBe(['paid', 24, 1440])
        ->and(Settings::fromConfig(['upgrade' => ['grant_on' => 'Immediate']])->grantOn)->toBe('paid')
        ->and(Settings::fromConfig(['upgrade' => ['grant_on' => 'immediate'], 'renewal_wait_hours' => 0])->renewalWaitHours)->toBe(0);
});

it('formats minor units by the currency exponent', function () {
    expect([Amount::format(690, 'EUR'), Amount::format(5, 'EUR'), Amount::format(100, 'JPY'), Amount::format(1500, 'KWD'), Amount::format(-690, 'EUR')])
        ->toBe(['6.90 EUR', '0.05 EUR', '100 JPY', '1.500 KWD', '-6.90 EUR']);
});

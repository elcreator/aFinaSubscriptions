<?php

use Elcreator\aFinaSubscriptions\Events\RevocationContract;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

/** An active yearly silver subscription of user 42: 6900 paid, 12 downloads granted. */
function afsubYearly(): string
{
    return afsubActive('silver-yearly', 'price_silver_y', 6900);
}

function afsubRevocations(): Revocations
{
    return Container::getInstance()->make(Revocations::class);
}

function afsubSignIn(): void
{
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
}

it('takes back the credits the manager decided with the refund, once the kernel confirms it', function () {
    $uuid = afsubYearly();
    afsubSignIn();
    afsubAt('2026-12-10 12:00:00');

    $receipt = Container::getInstance()->make(Refunds::class)->endNow($uuid, 'Charged by mistake', 'manager', ['downloads' => 5]);

    expect(afsubEvents(RevocationContract::TYPE))->toBe([]);

    afsubDeliver();
    afsubDeliver();
    $events = afsubEvents(RevocationContract::TYPE);
    $period = afsubPeriod('in_1');

    expect($events)->toHaveCount(1)
        ->and($events[0]->source_entity_type)->toBe('subscription')
        ->and($events[0]->source_entity_id)->toBe($uuid)
        ->and($events[0]->payload)->toEqual([
            'allowance_id' => 'afsub:' . $period->uuid . ':downloads', 'environment' => 'test', 'local_user_id' => '42', 'allowance' => 'downloads',
            'period_start' => AFSUB_PERIOD_START, 'period_end' => AFSUB_PERIOD_END, 'revoke' => 5, 'proposed' => 12, 'actor' => 'manager:1',
            'reason' => 'Charged by mistake', 'revision' => 1, 'subscription_id' => $uuid, 'refund_id' => $receipt->refundId,
        ])
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'decided', 'source' => 'package', 'revoke' => 5, 'proposed' => 12]);
});

it('lets a refund sent without a credits decision wait for the manager, and publishes nothing for a decision of 0', function () {
    $uuid = afsubYearly();
    afsubSignIn();
    Container::getInstance()->make(Refunds::class)->endNow($uuid, 'Goodwill');
    afsubDeliver();
    afsubDeliver();
    $row = DB::table('afsub_revocations')->first();

    expect($row)->toMatchObject(['status' => 'awaiting', 'source' => 'package', 'proposed' => 12, 'revoke' => null])
        ->and(afsubRevocations()->awaitingCount())->toBe(1);

    afsubRevocations()->decide((string) $row->uuid, 0, 'manager:1', 'Keeps them', '2026-12-10T12:00:00.000Z');

    expect(afsubEvents(RevocationContract::TYPE))->toBe([])
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'decided', 'revoke' => 0])
        ->and(afsubRefusal(fn () => afsubRevocations()->decide((string) $row->uuid, 1, 'manager:1', '', '2026-12-10T12:00:00.000Z')))->toBe('revocation_decided');
});

it('proposes credits in proportion to dashboard refunds, rounded down, and waits for the manager to decide each', function () {
    $uuid = afsubYearly();
    afsubAt('2027-01-06 10:00:00');
    afsubDashboardRefund('in_1', 2000, 're_dash_1');
    afsubDashboardRefund('in_1', 2000, 're_dash_2');
    afsubDeliver();
    afsubDeliver();
    [$first, $second] = DB::table('afsub_revocations')->orderBy('id')->get()->all();

    // 12 x 2000 / 6900 = 3.47 -> 3; 12 x 4000 / 6900 = 6.96 -> 6, less the 3 proposed before.
    expect([$first->proposed, $second->proposed, $first->source, $first->status])->toBe([3, 3, 'outside', 'awaiting'])
        ->and(afsubRow($uuid)->revoked_at)->toBeNull()
        ->and(afsubEvents(RevocationContract::TYPE))->toBe([]);

    afsubRevocations()->decide((string) $first->uuid, 4, 'manager:1', 'Most of the year left', '2026-12-10T12:00:00.000Z');

    expect(afsubRefusal(fn () => afsubRevocations()->decide((string) $second->uuid, 9, 'manager:1', '', '2026-12-10T12:00:00.000Z')))->toBe('revoke_out_of_range');

    afsubRevocations()->decide((string) $second->uuid, 3, 'manager:1', '', '2026-12-10T12:05:00.000Z');
    $events = afsubEvents(RevocationContract::TYPE);

    expect(array_map(static fn ($e) => [$e->payload['revoke'], $e->payload['proposed'], $e->payload['revision']], $events))->toBe([[4, 3, 1], [3, 3, 2]])
        ->and($events[1]->payload)->not->toHaveKey('reason');
});

it('waits for the kernel id of its own refund before counting a refund of the period as outside', function () {
    $uuid = afsubYearly();
    $period = afsubPeriod('in_1');
    DB::table('afsub_refunds')->insert(['uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'subscription_id' => afsubRow($uuid)->id, 'period_id' => $period->id,
        'kind' => 'end_now', 'payment_id' => $period->payment_id, 'amount_minor' => 6900, 'currency' => 'EUR', 'idempotency_key' => 'afsub:refund:x:1',
        'reason' => 'r', 'actor_id' => 'manager:1', 'status' => 'intent', 'revoke' => '{"downloads":2}', 'created_at' => '2027-01-06 10:00:00',
        'updated_at' => '2027-01-06 10:00:00']);
    afsubAt('2027-01-06 10:00:00');
    afsubDashboardRefund('in_1', 6900, 're_dash_1');
    afsubDeliver();

    expect(DB::table('afsub_revocations')->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'afinasubscriptions/test/refunds.v1')->value('status'))->not->toBe('succeeded');

    afsubAt('2027-01-06 10:30:00');
    afsubDeliver();

    expect(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'awaiting', 'source' => 'outside', 'proposed' => 12]);
});

it('skips refunds of payments that are no subscription payment', function () {
    afsubYearly();
    afsubAt('2027-01-06 10:00:00');
    DB::table('afina_subscription_invoices')->update(['payment_id' => null]);
    afsubDashboardRefund('in_1', 100);
    DB::table('afsub_periods')->update(['payment_id' => 'other', 'invoice_ref' => 'other']);
    afsubDeliver();

    expect(DB::table('afsub_revocations')->count())->toBe(0)
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'afinasubscriptions/test/refunds.v1')->value('status'))->toBe('succeeded');
});

it('parks a refund of a subscription payment until its period is recorded and linked', function () {
    afsubYearly();
    afsubAt('2027-01-06 10:00:00');
    $period = (array) afsubPeriod('in_1');
    afsubDashboardRefund('in_1', 6900);
    DB::table('afsub_periods')->update(['invoice_ref' => 'held', 'payment_id' => 'held']);
    afsubDeliver();

    $delivery = static fn () => DB::table('afina_deliveries')->where('consumer_id', 'afinasubscriptions/test/refunds.v1')->first();
    expect(DB::table('afsub_revocations')->count())->toBe(0)
        ->and($delivery()->status)->toBe('parked');

    // Recorded but not linked to a subscription yet: still waits.
    DB::table('afsub_periods')->update(['invoice_ref' => $period['invoice_ref'], 'payment_id' => $period['payment_id'], 'subscription_id' => null, 'status' => 'unlinked']);
    afsubAt('2027-01-06 10:05:00');
    afsubDeliver();
    expect($delivery()->status)->toBe('parked');

    DB::table('afsub_periods')->update(['subscription_id' => $period['subscription_id'], 'status' => $period['status']]);
    afsubAt('2027-01-06 10:30:00');
    afsubDeliver();

    expect($delivery()->status)->toBe('succeeded')
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'awaiting', 'source' => 'outside']);
});

it('checks the AllowanceRevoked contract', function () {
    expect(RevocationContract::errors(['allowance_id' => 'a', 'environment' => 'test', 'local_user_id' => '1', 'allowance' => 'downloads',
        'period_start' => AFSUB_PERIOD_START, 'period_end' => AFSUB_PERIOD_END, 'revoke' => 0, 'proposed' => 0, 'actor' => 'm', 'revision' => 1, 'extra' => 1]))
        ->toHaveKeys(['/revoke', '/extra'])->not->toHaveKey('/proposed');
});

<?php

use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFinaSubscriptions\Events\AllowanceContract;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

it('grants the level only once the first invoice is paid, with one period record allocated and its allowance', function () {
    $uuid = afsubCheckout();

    expect(afsubMock()->subscriptionCalls[0]['method'])->toBe('checkout')
        ->and(afsubMock()->subscriptionCalls[0]['request'])->toMatchArray(['local_ref' => $uuid, 'price_ref' => 'price_silver_m'])
        ->and(afsubRow($uuid)->status)->toBe('incomplete');

    // The provider reports the subscription active before the invoice: no access yet.
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'incomplete', 'subscription_ref' => 'sub_1', 'plan_code' => 'silver-monthly', 'kernel_revision' => 1])
        ->and(afsubEvents(MembershipContract::TYPE))->toBe([]);

    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();

    $row = afsubRow($uuid);
    $period = DB::table('afsub_periods')->first();
    $captured = afsubEvents('PaymentCaptured');
    $level = afsubEvents(MembershipContract::TYPE);
    $allowance = afsubEvents(AllowanceContract::TYPE);

    expect($row->status)->toBe('active')
        ->and((int) $row->paid_periods)->toBe(1)
        ->and($period)->toMatchObject(['status' => 'allocated', 'order_source' => SubscriptionInvoices::COMMERCE_SOURCE,
            'order_type' => SubscriptionInvoices::PERIOD_TYPE, 'order_id' => $period->uuid, 'plan_code' => 'silver-monthly', 'amount_minor' => 690])
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]->payload['allocations'][0])->toMatchArray(['commerce_source' => 'subscriptions', 'order_local_id' => $period->uuid, 'amount_minor' => 690])
        ->and($level)->toHaveCount(1)
        ->and($level[0]->payload)->toMatchArray(['local_user_id' => '42', 'environment' => 'test', 'level' => 'silver', 'past_due' => false,
            'reason' => 'subscribed', 'revision' => 1, 'changed_at' => '2026-12-06T09:59:30.000Z', 'subscription_id' => $uuid])
        ->and($level[0]->source_entity_type)->toBe('member')
        ->and($level[0]->source_entity_id)->toBe('test:42')
        ->and($allowance)->toHaveCount(1)
        ->and($allowance[0]->payload)->toEqual([
            'allowance_id' => 'afsub:' . $period->uuid . ':downloads',
            'environment' => 'test',
            'local_user_id' => '42',
            'allowance' => 'downloads',
            'quantity' => 1,
            'period_start' => AFSUB_PERIOD_START,
            'period_end' => AFSUB_PERIOD_END,
            'subscription_id' => $uuid,
            'plan_ref' => 'silver-monthly',
        ])
        ->and(afsubMember()->level)->toBe('silver')
        ->and(collect(afsubDeliveries())->pluck(1)->unique()->values()->all())->toBe(['succeeded']);
});

it('records a renewal as a second period with its own allocation and allowance, without a level event', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();

    $periods = DB::table('afsub_periods')->orderBy('id')->get();

    expect($periods->pluck('status')->all())->toBe(['allocated', 'allocated'])
        ->and((int) afsubRow($uuid)->paid_periods)->toBe(2)
        ->and(afsubRow($uuid)->current_period_end)->toBe('2027-02-06T09:59:00.000Z')
        ->and(afsubEvents('PaymentCaptured'))->toHaveCount(2)
        ->and(array_map(static fn ($e) => $e->payload['allocations'][0]['order_local_id'], afsubEvents('PaymentCaptured')))->toBe($periods->pluck('uuid')->all())
        ->and(array_map(static fn ($e) => $e->payload['period_end'], afsubEvents(AllowanceContract::TYPE)))->toBe([AFSUB_PERIOD_END, '2027-02-06T09:59:00.000Z'])
        ->and(afsubEvents(MembershipContract::TYPE))->toHaveCount(1);
});

it('settles a paid invoice that arrives before its subscription is known once the subscription is linked', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', null));
    afsubDeliver();

    expect(DB::table('afsub_periods')->value('status'))->toBe('unlinked')
        ->and(afsubEvents('PaymentCaptured'))->toBe([])
        ->and(afsubRow($uuid)->status)->toBe('incomplete');

    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubDeliver();

    expect(DB::table('afsub_periods')->value('status'))->toBe('allocated')
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(afsubEvents('PaymentCaptured'))->toHaveCount(1)
        ->and(afsubMember()->level)->toBe('silver');
});

it('upgrades now through the provider, once per click, and gives the higher level only once the prorated invoice is settled', function () {
    $uuid = afsubActive();

    $first = afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    $again = afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubDeliver();

    expect([$first->action, $first->outcome, $again->outcome])->toBe(['change_now', 'confirmed', 'confirmed'])
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout', 'changePriceNow'])
        ->and(afsubRow($uuid))->toMatchObject(['plan_code' => 'gold-monthly', 'granted_plan_code' => 'silver-monthly', 'status' => 'active',
            'current_period_end' => AFSUB_PERIOD_END])
        ->and(afsubMember()->level)->toBe('silver')
        ->and(afsubEvents(MembershipContract::TYPE))->toHaveCount(1)
        ->and(afsubSubscriptions()->forUser('test', 42)[0])->toMatchArray(['plan' => 'gold-monthly', 'level' => 'silver']);

    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'update', 'amount_minor' => 800, 'price' => 'price_gold_m',
        'period_start' => '2026-12-06T10:00:00.000Z', 'occurred_at' => '2026-12-06T10:00:30.000Z']));
    afsubDeliver();

    expect(DB::table('afsub_periods')->where('invoice_ref', 'in_2')->first())->toMatchObject(['status' => 'allocated', 'plan_code' => 'gold-monthly', 'amount_minor' => 800])
        ->and(afsubRow($uuid)->granted_plan_code)->toBe('gold-monthly')
        ->and(afsubMember()->level)->toBe('gold')
        ->and(afsubEvents(MembershipContract::TYPE)[1]->payload)->toMatchArray(['level' => 'gold', 'previous_level' => 'silver', 'reason' => 'upgraded',
            'revision' => 2, 'changed_at' => '2026-12-06T10:00:30.000Z', 'plan_code' => 'gold-monthly'])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and(afsubEvents('PaymentCaptured'))->toHaveCount(2);
});

it('keeps the lower level when the prorated invoice of an upgrade fails, through the grace window', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubWebhook('evt_fail_up', 'invoice.payment_failed', ['payment_id' => 'pi_up', 'invoice_id' => 'in_up', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'failure_code' => 'card_declined', 'occurred_at' => '2026-12-06T10:00:10.000Z']);
    afsubWebhook('evt_sub_pd', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'price' => 'price_gold_m',
        'occurred_at' => '2026-12-06T10:00:20.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'past_due', 'plan_code' => 'gold-monthly', 'granted_plan_code' => 'silver-monthly'])
        ->and(afsubMember())->toMatchObject(['level' => 'silver', 'past_due' => 1]);
});

it('gives the higher level as soon as the provider reports it when configured to', function () {
    $this->app = afsubBoot(['upgrade' => ['grant_on' => 'immediate']]);
    $uuid = afsubActive();
    afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubDeliver();

    expect(afsubRow($uuid)->granted_plan_code)->toBe('gold-monthly')
        ->and(afsubMember()->level)->toBe('gold')
        ->and(afsubEvents(MembershipContract::TYPE)[1]->payload)->toMatchArray(['level' => 'gold', 'reason' => 'upgraded']);
});

it('ends access at the end of the last accepted period when the renewal is not accepted', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    $waiting = afsubRow($uuid);

    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'currency' => 'USD', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();

    expect($waiting)->toMatchObject(['status' => 'active', 'covered_until' => AFSUB_PERIOD_END, 'deadline_at' => '2027-01-07T09:59:00.000Z'])
        ->and(DB::table('afsub_periods')->where('invoice_ref', 'in_2')->value('attention'))->toBe('currency_mismatch')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => AFSUB_PERIOD_END, 'provider_status' => 'active'])
        ->and(afsubMember()->level)->toBeNull()
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['reason' => 'ended', 'previous_level' => 'silver']);
});

it('ends access when no renewal is paid within the renewal wait although the provider still reports the subscription active', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-07 09:58:59');
    $before = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubAt('2027-01-07 09:59:00');
    $after = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    expect([$before['expired'], $after['expired']])->toBe([0, 1])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => '2027-01-07T09:59:00.000Z'])
        ->and(afsubMember()->level)->toBeNull();
});

it('schedules a downgrade at the provider, keeps the level until the provider applies it, then bills the lower plan', function () {
    $uuid = afsubActive('gold-monthly', 'price_gold_m', 1490);

    $result = afsubSubscriptions()->changePlan($uuid, 'silver-monthly', 'evo-web-user:42');
    afsubDeliver();

    expect($result->action)->toBe('change_at_period_end')
        ->and(afsubRow($uuid))->toMatchObject(['plan_code' => 'gold-monthly', 'pending_plan_code' => 'silver-monthly', 'pending_effective_at' => AFSUB_PERIOD_END])
        ->and(afsubMember()->level)->toBe('gold')
        ->and(afsubSubscriptions()->changePlan($uuid, 'silver-monthly', 'evo-web-user:42')->outcome)->toBe('confirmed')
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout', 'schedulePriceChange']);

    // The provider applies the scheduled price at the renewal.
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['price' => 'price_silver_m', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:05.000Z']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:20.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['plan_code' => 'silver-monthly', 'pending_plan_code' => null, 'status' => 'active'])
        ->and(afsubMember()->level)->toBe('silver')
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['level' => 'silver', 'reason' => 'downgraded',
            'changed_at' => '2027-01-06T09:59:05.000Z'])
        ->and(DB::table('afsub_periods')->where('invoice_ref', 'in_2')->value('plan_code'))->toBe('silver-monthly')
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1);
});

it('drops a scheduled downgrade when the current plan is chosen again', function () {
    $uuid = afsubActive('gold-monthly', 'price_gold_m', 1490);
    afsubSubscriptions()->changePlan($uuid, 'silver-monthly', 'evo-web-user:42');
    afsubDeliver();

    $drop = afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubDeliver();

    expect($drop->action)->toBe('drop_scheduled_change')
        ->and(afsubMock()->subscriptionCalls[2]['request'])->toMatchArray(['price_ref' => 'price_gold_m'])
        ->and(afsubRow($uuid))->toMatchObject(['plan_code' => 'gold-monthly', 'pending_plan_code' => null])
        ->and(afsubCaught(fn () => afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42'))->refusal)->toBe('same_plan');
});

it('reads a scheduled change back from the provider when it is still shown after its time', function () {
    $uuid = afsubActive('gold-monthly', 'price_gold_m', 1490);
    afsubSubscriptions()->changePlan($uuid, 'silver-monthly', 'evo-web-user:42');
    afsubDeliver();

    // The renewal notification got lost; the provider holds the applied price.
    afsubAt('2027-01-06 10:58:00');
    afsubMock()->subscriptions['sub_1'] = new Elcreator\aFina\Finance\Data\SubscriptionState('sub_1', 'active', '2027-01-06T10:57:00.000Z', 'prod_silver',
        'price_silver_m', AFSUB_PERIOD_END, '2027-02-06T09:59:00.000Z', false, null, null, 'cus_1', $uuid);
    // 10:58 is less than an hour after the scheduled time (09:59): not read yet.
    $early = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubAt('2027-01-06 11:00:00');
    $due = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubDeliver();
    $again = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    expect($early['reconciled'])->toBe(0)
        ->and($due['reconciled'])->toBe(1)
        ->and($again['reconciled'])->toBe(0)
        ->and(afsubRow($uuid))->toMatchObject(['plan_code' => 'silver-monthly', 'pending_plan_code' => null])
        ->and(afsubMember()->level)->toBe('silver');
});

it('keeps access after a cancel until the provider period ends, takes a resume back, and ends at the period end', function () {
    $uuid = afsubActive();

    afsubSubscriptions()->cancel($uuid, true, 'evo-web-user:42');
    afsubDeliver();
    $canceled = afsubRow($uuid);

    afsubSubscriptions()->resume($uuid, 'evo-web-user:42');
    afsubDeliver();
    $resumed = afsubRow($uuid);

    afsubSubscriptions()->cancel($uuid, true, 'evo-web-user:42');
    afsubDeliver();
    afsubAt('2027-01-06 09:58:00');
    $before = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubAt('2027-01-06 10:00:00');
    $after = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    expect([$canceled->status, $canceled->deadline_at, $resumed->status, $resumed->deadline_at])->toBe(['canceled', AFSUB_PERIOD_END, 'active', '2027-01-07T09:59:00.000Z'])
        ->and([$before['expired'], $after['expired']])->toBe([0, 1])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => AFSUB_PERIOD_END, 'deadline_at' => null])
        ->and(afsubMember()->level)->toBeNull()
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['previous_level' => 'silver', 'reason' => 'ended',
            'changed_at' => AFSUB_PERIOD_END, 'revision' => 2])
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->not->toHaveKey('level');

    // The provider's own end changes nothing more.
    afsubWebhook('evt_sub_end', 'subscription.deleted', afsubState($uuid, ['status' => 'canceled', 'cancel_at_period_end' => true,
        'canceled_at' => AFSUB_PERIOD_END, 'occurred_at' => '2027-01-06T09:59:30.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid)->status)->toBe('ended')
        ->and(afsubEvents(MembershipContract::TYPE))->toHaveCount(2);
});

it('opens the grace window at the first failed attempt and closes it when a retry is paid', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_fail_1', 'invoice.payment_failed', ['payment_id' => 'pi_in_2', 'invoice_id' => 'in_2', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-01-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T09:59:00.000Z']);
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    $pastDue = afsubRow($uuid);
    $flag = collect(afsubEvents(MembershipContract::TYPE))->last()->payload;

    afsubAt('2027-01-09 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-09T09:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-09T09:59:10.000Z']));
    afsubDeliver();

    expect($pastDue)->toMatchObject(['status' => 'past_due', 'failing_since' => '2027-01-06T09:59:00.000Z', 'past_due_since' => '2027-01-06T09:59:00.000Z',
        'grace_until' => '2027-01-13T09:59:00.000Z', 'deadline_at' => '2027-01-13T09:59:00.000Z'])
        ->and($flag)->toMatchArray(['level' => 'silver', 'past_due' => true, 'reason' => 'past_due', 'access_until' => '2027-01-13T09:59:00.000Z'])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'failing_since' => null, 'past_due_since' => null, 'grace_until' => null])
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['level' => 'silver', 'past_due' => false, 'reason' => 'recovered']);
});

it('ends access when the grace window runs out and asks the provider once to end the subscription now', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubRemoteStatus('past_due');

    afsubAt('2027-01-13 09:59:09');
    $early = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubAt('2027-01-13 10:00:00');
    $due = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubDeliver();
    $again = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    $cancels = array_values(array_filter(afsubMock()->subscriptionCalls, static fn ($c) => $c['method'] === 'cancel'));

    expect([$early['expired'], $due['expired'], $due['cancel_requested'], $again['cancel_requested']])->toBe([0, 1, 1, 0])
        ->and($cancels)->toHaveCount(1)
        ->and($cancels[0]['request']['at_period_end'])->toBeFalse()
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => '2027-01-13T09:59:10.000Z', 'provider_status' => 'canceled',
            'grace_cancel_status' => 'requested', 'grace_cancel_window' => '2027-01-13T09:59:10.000Z', 'grace_cancel_claim' => null])
        ->and(afsubMember()->level)->toBeNull()
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['reason' => 'grace_expired', 'changed_at' => '2027-01-13T09:59:10.000Z']);
});

it('keeps access in grace when the provider gives up before the site grace window ends', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubAt('2027-01-08 10:00:00');
    afsubWebhook('evt_sub_3', 'subscription.deleted', afsubState($uuid, ['status' => 'canceled', 'canceled_at' => '2027-01-08T09:59:00.000Z',
        'occurred_at' => '2027-01-08T09:59:00.000Z']));
    afsubDeliver();
    $grace = afsubRow($uuid);

    afsubAt('2027-01-13 10:00:00');
    $tick = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    expect($grace)->toMatchObject(['status' => 'grace', 'grace_until' => '2027-01-13T09:59:10.000Z'])
        ->and(afsubMember()->level)->toBeNull()
        ->and([$tick['expired'], $tick['cancel_requested']])->toBe([1, 0])
        ->and(afsubRow($uuid)->status)->toBe('ended');
});

it('takes the subscription back when the provider reports a newer paid state after the grace window ended', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::UNKNOWN;
    afsubAt('2027-01-13 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $ended = afsubRow($uuid)->status;

    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'occurred_at' => '2027-01-13T09:59:30.000Z',
        'period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2027-01-13T09:59:40.000Z', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z']));
    afsubDeliver();

    expect($ended)->toBe('ended')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'ended_at' => null])
        ->and(afsubMember()->level)->toBe('silver');
});

it('ignores a late state and a repeated invoice, and applies a newer revision', function () {
    $uuid = afsubActive();
    $subscriber = $this->app->make(Elcreator\aFina\Events\SubscriptionRegistry::class)->subscriber('afinasubscriptions/test/subscriptions.v1');
    $connection = afsubConnectionFor()->id();
    $state = static fn (int $revision, string $status) => Elcreator\aFina\Events\Subscriptions\SubscriptionEvents::event('SubscriptionChanged', [
        'subscription_id' => 'sub_1', 'provider' => 'mock', 'provider_account' => 'acct_demo', 'environment' => 'test', 'status' => $status,
        'plan_ref' => 'prod_silver', 'price_ref' => 'price_silver_m', 'current_period_start' => AFSUB_PERIOD_START, 'current_period_end' => AFSUB_PERIOD_END,
        'cancel_at_period_end' => false, 'local_ref' => $uuid, 'revision' => $revision, 'observed_at' => '2026-12-06T09:59:50.000Z',
    ], 'afina', $connection, '2026-12-06T09:59:50.000Z');
    $paid = afsubEvents('SubscriptionInvoicePaid')[0];
    $repeat = new Elcreator\aFina\Events\IntegrationEvent(Elcreator\aFina\Events\IntegrationEvent::newId(), $paid->event_type, 1, 'afina',
        $paid->source_entity_type, $paid->source_entity_id, $paid->connection_id, $paid->occurred_at, $paid->recorded_at, $paid->correlation_id, null, $paid->payload);

    $late = $subscriber->handle($state(1, 'canceled'));
    $twice = $subscriber->handle($repeat);
    $newer = $subscriber->handle($state(7, 'canceled'));

    expect($late->receipt)->toMatchArray(['skipped' => 'stale'])
        ->and($twice->receipt)->toMatchArray(['duplicate' => true])
        ->and(DB::table('afsub_periods')->count())->toBe(1)
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and($newer->receipt)->toMatchArray(['applied' => 7, 'status' => 'ended'])
        ->and(afsubRow($uuid)->kernel_revision)->toBe(7);
});

it('records an allocation conflict for attention and grants nothing for it', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    // E.g. a refund in the provider's dashboard announced the held payment under the invoice first.
    $this->app->make(SubscriptionInvoices::class)->allocateToSubscriptions(afsubConnectionFor()->id(), 'in_1');
    afsubDeliver();

    expect(DB::table('afsub_periods')->first())->toMatchObject(['status' => 'attention', 'attention' => 'allocation_conflict', 'order_id' => null])
        ->and(afsubRow($uuid)->status)->toBe('incomplete')
        ->and(afsubEvents(AllowanceContract::TYPE))->toBe([])
        ->and(afsubEvents(MembershipContract::TYPE))->toBe([]);
});

it('grants no level for a price no plan has, or an invoice in another currency', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid, ['price' => 'price_mystery']));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid, ['price' => 'price_mystery']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['currency' => 'USD', 'occurred_at' => '2026-12-06T09:59:40.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['plan_code' => null, 'attention' => 'unknown_price', 'status' => 'incomplete'])
        ->and(DB::table('afsub_periods')->orderBy('id')->pluck('attention')->all())->toBe(['unknown_price', 'currency_mismatch'])
        ->and(afsubEvents(MembershipContract::TYPE))->toBe([])
        ->and(afsubEvents('PaymentCaptured'))->toBe([]);
});

it('fails with a coded permanent error when the minimisation policy hides members, and skips other sources', function () {
    $subscriber = $this->app->make(Elcreator\aFina\Events\SubscriptionRegistry::class)->subscriber('afinasubscriptions/test/subscriptions.v1');
    $thin = new Elcreator\aFina\Events\IntegrationEvent(Elcreator\aFina\Events\IntegrationEvent::newId(), 'SubscriptionChanged', 1, 'afina', 'subscription',
        'c:sub_1', 'c', '2026-12-06T09:59:00.000Z', '2026-12-06T09:59:00.000Z', Elcreator\aFina\Events\IntegrationEvent::newId(), null,
        ['status' => 'active', 'environment' => 'test']);
    $other = new Elcreator\aFina\Events\IntegrationEvent(Elcreator\aFina\Events\IntegrationEvent::newId(), 'SubscriptionChanged', 1, 'bmc', 'subscription',
        'c:sub_1', 'c', '2026-12-06T09:59:00.000Z', '2026-12-06T09:59:00.000Z', Elcreator\aFina\Events\IntegrationEvent::newId(), null, []);

    $error = afsubCaught(fn () => $subscriber->handle($thin));

    expect($error)->toBeInstanceOf(Elcreator\aFina\Delivery\PermanentIntegrationException::class)
        ->and($error->getMessage())->toStartWith('MINIMISATION_POLICY_MISSING:')
        ->and($subscriber->handle($other)->receipt)->toBe(['skipped' => 'not_handled'])
        ->and($this->app['config']->get('cms.settings.aFina.minimisation.recipients')['afinasubscriptions/live/subscriptions.v1'])
        ->toBe(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::MINIMISATION);
});

it('asks the provider to cancel again when a later grace window runs out after a recovery', function () {
    $uuid = afsubActive();
    $ticker = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class);

    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_pd_1', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubRemoteStatus('past_due');
    // The provider refuses the first cancel and keeps retrying: the later payment is a real recovery, not one to refund.
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::REJECTED;
    afsubAt('2027-01-13 10:00:00');
    $first = $ticker->run();
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::CONFIRMED;
    afsubDeliver();
    $requested = afsubRow($uuid)->cancel_requested_at;

    // The customer pays after all and the provider takes the subscription back.
    afsubAt('2027-01-13 10:05:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-13T10:04:00.000Z']));
    afsubWebhook('evt_back', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-13T10:04:10.000Z']));
    afsubDeliver();
    $recovered = afsubRow($uuid);
    afsubSeedRemote($uuid, 'price_silver_m', '2027-01-13T10:04:10.000Z');

    afsubAt('2027-02-06 10:00:00');
    afsubWebhook('evt_pd_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => '2027-02-06T09:59:00.000Z',
        'period_end' => '2027-03-06T09:59:00.000Z', 'occurred_at' => '2027-02-06T09:59:10.000Z']));
    afsubDeliver();
    afsubRemoteStatus('past_due');
    afsubAt('2027-02-13 10:00:00');
    $second = $ticker->run();
    afsubDeliver();

    $cancels = array_values(array_filter(afsubMock()->subscriptionCalls, static fn ($c) => $c['method'] === 'cancel'));

    expect([$first['cancel_requested'], $second['cancel_requested']])->toBe([0, 1])
        ->and($requested)->not->toBeNull()
        ->and($recovered)->toMatchObject(['status' => 'active', 'cancel_requested_at' => null, 'past_due_since' => null, 'grace_cancel_status' => 'rejected'])
        ->and(DB::table('afsub_periods')->whereNotNull('refund_status')->count())->toBe(0)
        ->and($cancels)->toHaveCount(2)
        ->and($cancels[0]['request']['idempotency_key'])->toBeString()->not->toBe($cancels[1]['request']['idempotency_key'])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => '2027-02-13T09:59:10.000Z'])
        ->and(afsubMember()->level)->toBeNull();
});

it('ends access at the first gap in the accepted periods, and a later accepted period pays again once it is current', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    // While the provider is still in the first period: the next period in another currency (not accepted), then the one after it.
    afsubWebhook('evt_in_b', 'invoice.paid', afsubInvoice('in_b', $uuid, ['billing_reason' => 'cycle', 'currency' => 'USD', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2026-12-08T09:59:00.000Z']));
    afsubWebhook('evt_in_c', 'invoice.paid', afsubInvoice('in_c', $uuid, ['billing_reason' => 'cycle', 'period_start' => '2027-02-06T09:59:00.000Z',
        'period_end' => '2027-03-06T09:59:00.000Z', 'occurred_at' => '2026-12-08T09:59:10.000Z']));
    afsubDeliver();
    $gap = afsubRow($uuid);
    afsubAt('2027-01-06 10:00:00');
    $tick = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $ended = afsubRow($uuid);

    afsubAt('2027-02-06 10:00:00');
    afsubWebhook('evt_sub_c', 'subscription.updated', afsubState($uuid, ['period_start' => '2027-02-06T09:59:00.000Z', 'period_end' => '2027-03-06T09:59:00.000Z',
        'occurred_at' => '2027-02-06T09:59:30.000Z']));
    afsubDeliver();

    expect(DB::table('afsub_periods')->orderBy('id')->pluck('status')->all())->toBe(['allocated', 'attention', 'allocated'])
        ->and($gap)->toMatchObject(['status' => 'active', 'covered_until' => AFSUB_PERIOD_END, 'deadline_at' => AFSUB_PERIOD_END])
        ->and($tick['expired'])->toBe(1)
        ->and($ended)->toMatchObject(['status' => 'ended', 'ended_at' => AFSUB_PERIOD_END])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'covered_until' => '2027-03-06T09:59:00.000Z', 'ended_at' => null]);
});

/** A Ticker whose provider client first runs $before once, e.g. a recovery applied after the tick selected its rows. */
function afsubTickerWith(Closure $before): Elcreator\aFinaSubscriptions\Ticker
{
    $app = Illuminate\Container\Container::getInstance();

    return new Elcreator\aFinaSubscriptions\Ticker(
        $app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class),
        $app->make(Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore::class),
        $app->make(Elcreator\aFinaSubscriptions\Settings::class),
        $app->make(Elcreator\aFinaSubscriptions\Support\Clock::class),
        static function () use ($app, &$before) {
            if ($before !== null) {
                $run = $before;
                $before = null;
                $run();
            }

            return $app->make(Elcreator\aFina\Finance\Subscriptions\RecurringPayments::class);
        },
        static fn () => $app->make(Elcreator\aFina\Connections\ConnectionRepository::class),
        static fn () => $app->make(SubscriptionInvoices::class),
        $app->make(Elcreator\aFinaSubscriptions\Withdrawal\Consents::class),
        $app->make(Elcreator\aFinaSubscriptions\Periods\PeriodSettler::class),
    );
}

/** The provider takes a past-due subscription back: the renewal is paid and the state is active again. */
function afsubRecover(string $uuid, string $subscription, string $invoice): void
{
    afsubWebhook('evt_' . $invoice, 'invoice.paid', afsubInvoice($invoice, $uuid, ['subscription_id' => $subscription, 'billing_reason' => 'cycle',
        'period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-13T09:59:30.000Z']));
    afsubWebhook('evt_back_' . $subscription, 'subscription.updated', afsubState($uuid, ['subscription_id' => $subscription, 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-13T09:59:40.000Z']));
    afsubDeliver();
}

it('asks no grace-end cancel for a subscription that recovered after the tick selected it', function () {
    $first = afsubActive();
    $second = afsubCheckout('silver-monthly', 43, 'form-2');
    afsubWebhook('evt_b_sub', 'subscription.updated', afsubState($second, ['subscription_id' => 'sub_2', 'customer' => 'cus_2']));
    afsubWebhook('evt_b_in', 'invoice.paid', afsubInvoice('in_b1', $second, ['subscription_id' => 'sub_2']));
    afsubDeliver();
    afsubAt('2027-01-06 10:00:00');

    foreach ([[$first, 'sub_1'], [$second, 'sub_2']] as [$uuid, $subscription]) {
        afsubWebhook('evt_pd_' . $subscription, 'subscription.updated', afsubState($uuid, ['subscription_id' => $subscription, 'status' => 'past_due',
            'occurred_at' => '2027-01-06T09:59:10.000Z']));
    }

    afsubDeliver();
    afsubRemoteStatus('past_due');
    afsubAt('2027-01-13 10:00:00');
    $tick = afsubTickerWith(static fn () => afsubRecover($second, 'sub_2', 'in_b2'))->run();
    $cancels = array_values(array_filter(afsubMock()->subscriptionCalls, static fn ($c) => $c['method'] === 'cancel'));

    expect([$tick['expired'], $tick['cancel_requested']])->toBe([2, 1])
        ->and(array_map(static fn ($c) => $c['request']['subscription_ref'], $cancels))->toBe(['sub_1'])
        ->and(afsubRow($first))->toMatchObject(['status' => 'ended'])
        ->and(afsubRow($first)->cancel_requested_at)->not->toBeNull()
        ->and(afsubRow($second))->toMatchObject(['status' => 'active', 'provider_status' => 'active', 'cancel_requested_at' => null, 'attention' => null])
        ->and(afsubMember(43)->level)->toBe('silver');
});

it('records no grace-end cancel when the subscription recovered while the provider was asked', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_pd_1', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubRemoteStatus('past_due');
    afsubAt('2027-01-13 10:00:00');
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::REJECTED;

    // The recovery lands after the claim while the provider's read still shows past due; the rejected cancel is not recorded.
    $during = [];
    $tick = afsubTickerWith(static function () use ($uuid, &$during) {
        afsubRecover($uuid, 'sub_1', 'in_2');
        $during = [count(afsubEvents(AllowanceContract::TYPE)), (bool) DB::table('afsub_periods')->where('invoice_ref', 'in_2')->value('allowance_pending')];
    })->run();

    expect([$tick['expired'], $tick['cancel_requested']])->toBe([1, 0])
        ->and($during)->toBe([1, true])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(2)
        ->and((bool) DB::table('afsub_periods')->where('invoice_ref', 'in_2')->value('allowance_pending'))->toBeFalse()
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toContain('cancel')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'cancel_requested_at' => null, 'attention' => null,
            'grace_cancel_status' => 'superseded', 'grace_cancel_claim' => null])
        ->and(DB::table('afsub_periods')->whereNotNull('refund_status')->count())->toBe(0);
});

it('gives no access from an accepted later period while the current period was not accepted', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid));
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid, ['currency' => 'USD']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2026-12-06T09:59:40.000Z']));
    afsubDeliver();
    $unpaid = afsubRow($uuid);
    $level = afsubMember()?->level;

    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();

    expect(DB::table('afsub_periods')->orderBy('id')->pluck('status')->all())->toBe(['attention', 'allocated'])
        ->and($unpaid)->toMatchObject(['status' => 'incomplete', 'covered_until' => null])
        ->and($level)->toBeNull()
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'covered_until' => '2027-02-06T09:59:00.000Z'])
        ->and(afsubMember()->level)->toBe('silver');
});

/** User 42's subscription past due from 2027-01-06, its grace window run out at the clock 2027-01-13 10:00, the provider still retrying. */
function afsubGraceRunOut(): string
{
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_pd_1', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubRemoteStatus('past_due');
    afsubAt('2027-01-13 10:00:00');

    return $uuid;
}

/** Collects RECOVERED_AFTER_GRACE_CANCEL alerts. */
function afsubRefundAlerts(): ArrayObject
{
    $alerts = new ArrayObject();
    Illuminate\Container\Container::getInstance()['events']->listen(Elcreator\aFinaSubscriptions\Periods\PeriodSettler::RECOVERED_AFTER_GRACE_CANCEL,
        static function (array $payload) use ($alerts) {
            $alerts[] = $payload;
        });

    return $alerts;
}

it('sends no grace-end cancel when the provider read right before it shows the subscription recovered', function () {
    $uuid = afsubGraceRunOut();

    $tick = afsubTickerWith(static function () use ($uuid) {
        afsubRecover($uuid, 'sub_1', 'in_2');
        afsubRemoteStatus('active');
    })->run();

    expect([$tick['expired'], $tick['cancel_requested'], $tick['refund_due']])->toBe([1, 0, 0])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(2)
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->not->toContain('cancel')
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toContain('subscription')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'cancel_requested_at' => null, 'grace_cancel_status' => 'superseded',
            'grace_cancel_claim' => null, 'grace_cancel_claimed_at' => null])
        ->and(afsubMember()->level)->toBe('silver');
});

it('marks the recovery a grace-end cancel overtook refund_due, alerts the operator and keeps access ended', function () {
    $uuid = afsubGraceRunOut();
    $alerts = afsubRefundAlerts();

    // The provider's read still shows past due while the recovery is applied after the claim; the cancel goes through.
    $tick = afsubTickerWith(static fn () => afsubRecover($uuid, 'sub_1', 'in_2'))->run();
    afsubDeliver();
    $period = DB::table('afsub_periods')->where('invoice_ref', 'in_2')->first();

    expect([$tick['expired'], $tick['cancel_requested'], $tick['refund_due']])->toBe([1, 0, 1])
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toContain('cancel')
        ->and($period)->toMatchObject(['status' => 'allocated', 'refund_status' => 'refund_due', 'refund_reason' => 'recovered_after_grace_cancel'])
        ->and((bool) $period->allowance_pending)->toBeFalse()
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and($alerts->getArrayCopy())->toBe([['period_id' => $period->uuid, 'subscription_id' => $uuid, 'environment' => 'test',
            'reason' => 'recovered_after_grace_cancel', 'grace_until' => '2027-01-13T09:59:10.000Z', 'at' => '2027-01-13T10:00:00.000Z']])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'provider_status' => 'canceled', 'grace_cancel_status' => 'requested',
            'grace_cancel_claim' => null])
        ->and(afsubMember()->level)->toBeNull();
});

it('marks a payment that arrives after the grace-end cancel refund_due and alerts the operator once', function () {
    $uuid = afsubGraceRunOut();
    $alerts = afsubRefundAlerts();
    $ticker = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class);
    $first = $ticker->run();
    afsubDeliver();

    afsubAt('2027-01-13 10:05:00');
    afsubRecover($uuid, 'sub_1', 'in_2');
    $again = $ticker->run();
    $period = DB::table('afsub_periods')->where('invoice_ref', 'in_2')->first();

    expect([$first['cancel_requested'], $again['refund_due']])->toBe([1, 1])
        ->and($period)->toMatchObject(['refund_status' => 'refund_due', 'refund_reason' => 'paid_after_grace_cancel'])
        ->and($alerts)->toHaveCount(1)
        ->and($alerts[0])->toMatchArray(['period_id' => $period->uuid, 'reason' => 'paid_after_grace_cancel'])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'provider_status' => 'canceled'])
        ->and(afsubMember()->level)->toBeNull();
});

it('holds a failed invoice of a subscription not linked yet and opens the grace window at that attempt once it is linked', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', null));
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_fail_1', 'invoice.payment_failed', ['payment_id' => 'pi_in_2', 'invoice_id' => 'in_2', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-01-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T09:59:00.000Z']);
    afsubDeliver();
    $held = DB::table('afsub_failures')->count();

    afsubAt('2027-01-08 10:00:00');
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-08T09:59:00.000Z']));
    afsubDeliver();

    expect($held)->toBe(1)
        ->and(afsubDeliveries())->each->toMatchArray([1 => 'succeeded'])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'past_due', 'failing_since' => '2027-01-06T09:59:00.000Z',
            'past_due_since' => '2027-01-06T09:59:00.000Z', 'grace_until' => '2027-01-13T09:59:00.000Z'])
        ->and(DB::table('afsub_failures')->count())->toBe(0);
});

it('asks no grace-end cancel once a recovery payment is accepted while the provider still reports past due', function () {
    $uuid = afsubGraceRunOut();
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-13T09:59:30.000Z']));
    afsubDeliver();

    $tick = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    expect([$tick['cancel_requested'], $tick['refund_due']])->toBe([0, 0])
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->not->toContain('cancel')
        ->and(afsubRow($uuid))->toMatchObject(['provider_status' => 'past_due', 'grace_cancel_claim' => null, 'cancel_requested_at' => null])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(2);
});

it('treats a period without an end as unbounded: an open-ended run takes later periods and one joining it opens it', function () {
    $uuid = afsubCheckout();
    $row = afsubRow($uuid);
    $period = static fn (string $invoice, string $start, ?string $end, string $plan) => DB::table('afsub_periods')->insert([
        'uuid' => (string) Illuminate\Support\Str::uuid(), 'environment' => 'test', 'connection_id' => $row->connection_id, 'invoice_ref' => $invoice,
        'subscription_ref' => 'sub_1', 'subscription_id' => $row->id, 'billing_reason' => 'cycle', 'period_start' => $start, 'period_end' => $end,
        'plan_code' => $plan, 'amount_minor' => 690, 'currency' => 'EUR', 'payment_id' => 'pi_' . $invoice, 'paid_at' => $start, 'status' => 'no_charge',
        'event_id' => (string) Illuminate\Support\Str::uuid(), 'created_at' => AFSUB_NOW, 'updated_at' => AFSUB_NOW,
    ]);
    $period('in_a', '2026-11-06T09:59:00.000Z', AFSUB_PERIOD_START, 'silver-monthly');
    $period('in_b', AFSUB_PERIOD_START, null, 'silver-monthly');
    $period('in_c', '2027-03-06T09:59:00.000Z', '2027-04-06T09:59:00.000Z', 'gold-monthly');
    $settler = $this->app->make(Elcreator\aFinaSubscriptions\Periods\PeriodSettler::class);

    expect($settler->coverage($row))->toBe([true, null, false, 'gold-monthly'])
        ->and($settler->coverage((object) ['id' => $row->id, 'current_period_start' => '2027-03-10T00:00:00.000Z', 'current_period_end' => null]))
        ->toBe([true, null, false, 'gold-monthly']);
});

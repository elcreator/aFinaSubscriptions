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

it('upgrades through the provider only once the prorated invoice is paid, and refuses a second upgrade meanwhile', function () {
    $uuid = afsubActive();

    $first = afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubDeliver();
    $pending = afsubRow($uuid);

    expect([$first->action, $first->outcome])->toBe(['change_now', 'pending'])
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->toBe(['checkout', 'changePriceWhenPaid'])
        ->and($pending)->toMatchObject(['plan_code' => 'silver-monthly', 'granted_plan_code' => 'silver-monthly', 'status' => 'active',
            'pending_update_plan_code' => 'gold-monthly', 'current_period_end' => AFSUB_PERIOD_END])
        ->and($pending->pending_update_ref)->toStartWith('mock_in_upd_')
        ->and(afsubMember()->level)->toBe('silver')
        ->and(afsubEvents(MembershipContract::TYPE))->toHaveCount(1)
        ->and(afsubSubscriptions()->forUser('test', 42)[0])->toMatchArray(['plan' => 'silver-monthly', 'level' => 'silver', 'pending_upgrade' => 'gold-monthly'])
        ->and(afsubRefusal(fn () => afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42')))->toBe('upgrade_pending');

    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice((string) $pending->pending_update_ref, $uuid, ['billing_reason' => 'update', 'amount_minor' => 800,
        'price' => 'price_gold_m', 'period_start' => '2026-12-06T10:00:00.000Z', 'occurred_at' => '2026-12-06T10:00:30.000Z']));
    afsubMock()->payUpdateInvoice('sub_1');
    afsubWebhook('evt_sub_up', 'subscription.updated', afsubState($uuid, ['price' => 'price_gold_m', 'plan' => 'prod_gold', 'occurred_at' => '2026-12-06T10:00:40.000Z']));
    afsubDeliver();

    expect(afsubPeriod((string) $pending->pending_update_ref))->toMatchObject(['status' => 'allocated', 'plan_code' => 'gold-monthly', 'amount_minor' => 800])
        ->and(afsubRow($uuid))->toMatchObject(['plan_code' => 'gold-monthly', 'granted_plan_code' => 'gold-monthly', 'pending_update_ref' => null,
            'pending_update_plan_code' => null])
        ->and(afsubMember()->level)->toBe('gold')
        ->and(afsubEvents(MembershipContract::TYPE)[1]->payload)->toMatchArray(['level' => 'gold', 'previous_level' => 'silver', 'reason' => 'upgraded',
            'revision' => 2, 'plan_code' => 'gold-monthly'])
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(1)
        ->and(afsubEvents('PaymentCaptured'))->toHaveCount(2);
});

it('keeps the paid plan, its level and no dunning when the top-up of an upgrade is not paid', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->changePlan($uuid, 'gold-monthly', 'evo-web-user:42');
    afsubDeliver();
    $invoice = (string) afsubRow($uuid)->pending_update_ref;
    afsubWebhook('evt_fail_up', 'invoice.payment_failed', ['payment_id' => 'pi_up', 'invoice_id' => $invoice, 'subscription_id' => 'sub_1', 'attempt' => 1,
        'billing_reason' => 'update', 'failure_code' => 'card_declined', 'occurred_at' => '2026-12-06T10:00:10.000Z']);
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'active', 'plan_code' => 'silver-monthly', 'granted_plan_code' => 'silver-monthly',
        'failing_since' => null, 'pending_update_plan_code' => 'gold-monthly'])
        ->and(afsubMember())->toMatchObject(['level' => 'silver', 'past_due' => 0])
        ->and(DB::table('afsub_history')->where('kind', 'failed')->value('to'))->toBe('update');

    afsubAt('2026-12-10 10:00:00');
    $this->app->make(\Elcreator\aFinaSubscriptions\Mail\Mails::class)->schedule();

    expect(DB::table('afsub_mails')->where('kind', 'dunning')->count())->toBe(0);

    // The provider dropped the unpaid update: the subscription can be upgraded again.
    afsubWebhook('evt_sub_drop', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2026-12-07T10:00:00.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid)->pending_update_ref)->toBeNull();
});

it('tracks the failed top-up of an upgrade applied at once like any failure', function () {
    $uuid = afsubActive();
    afsubWebhook('evt_sub_gold', 'subscription.updated', afsubState($uuid, ['price' => 'price_gold_m', 'occurred_at' => '2026-12-06T10:00:00.000Z']));
    afsubWebhook('evt_fail_up', 'invoice.payment_failed', ['payment_id' => 'pi_up', 'invoice_id' => 'in_up', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'billing_reason' => 'update', 'failure_code' => 'card_declined', 'occurred_at' => '2026-12-06T10:00:10.000Z']);
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['pending_update_ref' => null, 'failing_since' => '2026-12-06T10:00:10.000Z']);
});

it('keeps the lower level through the grace window when a provider that bills an unpaid upgrade reports it past due', function () {
    // A provider without ChangesPriceWhenPaid: the new price is reported at once and its top-up fails.
    $uuid = afsubActive();
    afsubWebhook('evt_sub_gold', 'subscription.updated', afsubState($uuid, ['price' => 'price_gold_m', 'occurred_at' => '2026-12-06T10:00:00.000Z']));
    afsubWebhook('evt_fail_up', 'invoice.payment_failed', ['payment_id' => 'pi_up', 'invoice_id' => 'in_up', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'billing_reason' => 'update', 'failure_code' => 'card_declined', 'occurred_at' => '2026-12-06T10:00:10.000Z']);
    afsubWebhook('evt_sub_pd', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'price' => 'price_gold_m',
        'occurred_at' => '2026-12-06T10:00:20.000Z']));
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'past_due', 'plan_code' => 'gold-monthly', 'granted_plan_code' => 'silver-monthly',
        'past_due_since' => '2026-12-06T10:00:10.000Z'])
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

it('ends access when the grace window runs out without calling the provider, and records the provider ending billing itself', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    $calls = count(afsubMock()->subscriptionCalls);

    afsubAt('2027-01-13 09:59:09');
    $early = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    afsubAt('2027-01-13 10:00:00');
    $due = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $again = $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $lapsed = afsubRow($uuid);

    // The provider's own dunning gives up after its last retry and cancels the subscription.
    afsubAt('2027-01-20 10:00:00');
    afsubWebhook('evt_sub_3', 'subscription.deleted', afsubState($uuid, ['status' => 'canceled', 'canceled_at' => '2027-01-20T09:59:00.000Z',
        'occurred_at' => '2027-01-20T09:59:00.000Z']));
    afsubDeliver();

    expect([$early['expired'], $due['expired'], $again['expired']])->toBe([0, 1, 0])
        ->and(afsubMock()->subscriptionCalls)->toHaveCount($calls)
        ->and($lapsed)->toMatchObject(['status' => 'ended', 'ended_at' => '2027-01-13T09:59:10.000Z', 'provider_status' => 'past_due'])
        ->and(collect(afsubEvents(MembershipContract::TYPE))->last()->payload)->toMatchArray(['reason' => 'grace_expired', 'changed_at' => '2027-01-13T09:59:10.000Z'])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'ended_at' => '2027-01-13T09:59:10.000Z', 'provider_status' => 'canceled'])
        ->and(afsubMember()->level)->toBeNull();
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
        ->and($tick['expired'])->toBe(1)
        ->and(afsubRow($uuid)->status)->toBe('ended');
});

it('restores access and grants the period allowance when a payment arrives after the grace window ended', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-01-13 10:00:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
    $ended = afsubRow($uuid)->status;
    $level = afsubMember()->level;

    // A later retry of the provider succeeds.
    afsubAt('2027-01-15 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'occurred_at' => '2027-01-15T09:59:30.000Z',
        'period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2027-01-15T09:59:40.000Z', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z']));
    afsubDeliver();
    $period = DB::table('afsub_periods')->where('invoice_ref', 'in_2')->first();

    expect([$ended, $level])->toBe(['ended', null])
        ->and(array_column(afsubMock()->subscriptionCalls, 'method'))->not->toContain('cancel')
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'active', 'ended_at' => null, 'covered_until' => '2027-02-06T09:59:00.000Z'])
        ->and(afsubMember()->level)->toBe('silver')
        ->and(collect(afsubEvents(AllowanceContract::TYPE))->pluck('payload.allowance_id')->all())
        ->toContain(AllowanceContract::allowanceId((string) $period->uuid, 'downloads'))
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount(2);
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

it('drops held failures an active state ended when it links, and keeps the later ones for the next grace window', function () {
    $uuid = afsubCheckout();
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', null));
    $failure = static fn (string $id, string $at) => afsubWebhook($id, 'invoice.payment_failed', ['payment_id' => 'pi_' . $id, 'invoice_id' => 'in_' . $id,
        'subscription_id' => 'sub_1', 'attempt' => 1, 'failure_code' => 'card_declined', 'occurred_at' => $at]);
    afsubAt('2026-12-20 10:00:00');
    $failure('f0', '2026-12-20T09:59:00.000Z');
    afsubAt('2027-01-06 10:00:00');
    $failure('f1', '2027-01-06T09:59:00.000Z');
    afsubDeliver();
    $held = DB::table('afsub_failures')->count();

    // The provider saw it active between the two failures (t0); that state reaches the site after both.
    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:00:00.000Z']));
    afsubDeliver();
    $linked = afsubRow($uuid);

    afsubAt('2027-01-08 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-08T09:59:00.000Z']));
    afsubDeliver();

    expect($held)->toBe(2)
        ->and($linked)->toMatchObject(['provider_status' => 'active', 'failing_since' => '2027-01-06T09:59:00.000Z', 'past_due_since' => null])
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'past_due', 'past_due_since' => '2027-01-06T09:59:00.000Z',
            'grace_until' => '2027-01-13T09:59:00.000Z'])
        ->and(DB::table('afsub_failures')->count())->toBe(0);
});

it('keeps held failures for the first state when a payment links the subscription before any state', function () {
    $uuid = afsubCheckout();
    $failure = static fn (string $id, string $at) => afsubWebhook($id, 'invoice.payment_failed', ['payment_id' => 'pi_' . $id, 'invoice_id' => 'in_' . $id,
        'subscription_id' => 'sub_1', 'attempt' => 1, 'failure_code' => 'card_declined', 'occurred_at' => $at]);
    afsubAt('2026-12-20 10:00:00');
    $failure('f0', '2026-12-20T09:59:00.000Z');
    afsubAt('2027-01-06 10:00:00');
    $failure('f1', '2027-01-06T09:59:00.000Z');
    afsubDeliver();
    // The first payment, with the local reference, reaches the site after both failures and links it.
    afsubWebhook('evt_in_1', 'invoice.paid', afsubInvoice('in_1', $uuid));
    afsubDeliver();
    $paid = afsubRow($uuid);
    $held = DB::table('afsub_failures')->count();

    afsubWebhook('evt_sub_1', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T09:00:00.000Z']));
    afsubDeliver();
    afsubAt('2027-01-08 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-08T09:59:00.000Z']));
    afsubDeliver();

    expect($paid)->toMatchObject(['subscription_ref' => 'sub_1', 'failing_since' => null])
        ->and($held)->toBe(2)
        ->and(afsubRow($uuid))->toMatchObject(['status' => 'past_due', 'past_due_since' => '2027-01-06T09:59:00.000Z',
            'grace_until' => '2027-01-13T09:59:00.000Z'])
        ->and(DB::table('afsub_failures')->count())->toBe(0);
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

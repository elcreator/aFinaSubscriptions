<?php

use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Events\AllowanceContract;
use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Security\Forbidden;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

function afsubRefunds(): Refunds
{
    return Container::getInstance()->make(Refunds::class);
}

/** Signs in manager 1 with the given permissions (the kernel's PaymentRefunder reads the same session). */
function afsubManager(array $permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund']): void
{
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = $permissions;
}

it('refunds the last period, paid by webhook only, through the kernel and ends access at once', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');

    $receipt = afsubRefunds()->endNow($uuid, 'Charged by mistake');
    $row = afsubRow($uuid);
    $refund = DB::table('afsub_refunds')->first();
    $level = afsubEvents(MembershipContract::TYPE);

    expect($receipt->toArray())->toMatchArray(['kind' => 'end_now', 'period_id' => afsubPeriod('in_2')->uuid, 'refund_status' => 'confirmed',
        'amount_minor' => 690, 'currency' => 'EUR', 'access_ended' => true, 'provider_cancel' => 'confirmed'])
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(afsubMock()->refunds[0]['money']['amount_minor'])->toBe(690)
        ->and(afsubMock()->refunds[0]['remote_payment_id'])->toBe('pi_in_2')
        ->and($refund->idempotency_key)->toBe('afsub:refund:' . afsubPeriod('in_2')->uuid . ':1')
        ->and($refund->reason)->toBe('Charged by mistake')
        ->and($refund->actor_id)->toBe('manager:1')
        ->and($row->status)->toBe('ended')
        ->and($row->revoked_at)->toBe('2027-01-10T12:00:00.000Z')
        ->and($row->revoke_reason)->toBe('refunded')
        ->and(afsubMember()->level)->toBeNull()
        ->and(end($level)->payload)->toMatchArray(['previous_level' => 'silver', 'reason' => 'ended'])->not->toHaveKey('level')
        ->and(afsubEvents('PaymentRefunded'))->toHaveCount(1)
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1)
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        // Only the last period is refunded: the first keeps its money.
        ->and(DB::table('afsub_refunds')->count())->toBe(1);
});

it('never refunds twice: a second click returns the same refund and calls nobody again', function () {
    $uuid = afsubRenewed();
    afsubManager();

    $first = afsubRefunds()->endNow($uuid, 'Charged by mistake');
    $second = afsubRefunds()->endNow($uuid, 'Clicked again');

    expect($second->refundId)->toBe($first->refundId)
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1)
        ->and(DB::table('afsub_refunds')->value('reason'))->toBe('Charged by mistake');
});

it('returns only what a refund made in the provider dashboard left, and sends nothing when it took everything', function () {
    $uuid = afsubRenewed();
    afsubDashboardRefund('in_2', 200);
    afsubManager();

    $partial = afsubRefunds()->endNow($uuid, 'Rest of the period');

    expect($partial->amountMinor)->toBe(490)
        ->and(afsubMock()->refunds)->toHaveCount(1);

    $this->app = afsubBoot();
    $other = afsubRenewed();
    afsubDashboardRefund('in_2', 690, 're_dash_all');
    afsubManager();

    $covered = afsubRefunds()->endNow($other, 'Refunded in Stripe already');

    expect($covered->status)->toBe('covered')
        ->and($covered->amountMinor)->toBe(0)
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($other)->status)->toBe('ended');
});

it('refuses without the package refund permission, and changes nothing when the kernel refuses', function () {
    $uuid = afsubRenewed();
    afsubManager(['subscriptions_view']);

    expect(afsubCaught(fn () => afsubRefunds()->endNow($uuid, 'x')))->toBeInstanceOf(Forbidden::class);

    afsubManager(['subscriptions_view', 'subscriptions_refund']);

    expect(afsubCaught(fn () => afsubRefunds()->endNow($uuid, 'No kernel key')))->toBeInstanceOf(Forbidden::class)
        ->and(DB::table('afsub_refunds')->count())->toBe(0);

    // A package gate that lets the call through while the kernel's session still lacks afina_refund.
    $this->app->instance(Elcreator\aFinaSubscriptions\Security\Gate::class, new Elcreator\aFinaSubscriptions\Security\Gate(static fn () => true, static fn () => 1));
    $this->app->forgetInstance(Refunds::class);

    expect(afsubRefusal(fn () => afsubRefunds()->endNow($uuid, 'No kernel key')))->toBe('refund_refused')
        ->and(afsubCaught(fn () => afsubRefunds()->endNow($uuid, 'No kernel key'))->providerCode)->toBe('permission_denied')
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(afsubRow($uuid)->revoked_at)->toBeNull()
        ->and(DB::table('afsub_refunds')->value('status'))->toBe('refused')
        ->and(afsubMock()->refunds)->toBe([]);

    afsubManager();
    $receipt = afsubRefunds()->endNow($uuid, 'Now with the key');

    expect($receipt->status)->toBe('confirmed')
        ->and(DB::table('afsub_refunds')->value('attempt'))->toBe(1);
});

it('keeps access when the provider rejects the refund, and retries with a new key', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubMock()->nextRefund = OutcomeStatus::REJECTED;

    expect(afsubRefusal(fn () => afsubRefunds()->endNow($uuid, 'Try')))->toBe('refund_failed')
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(afsubMember()->level)->toBe('silver');

    afsubMock()->nextRefund = OutcomeStatus::CONFIRMED;
    $receipt = afsubRefunds()->endNow($uuid, 'Try again');

    expect($receipt->status)->toBe('confirmed')
        ->and(DB::table('afsub_refunds')->value('idempotency_key'))->toEndWith(':2')
        ->and(afsubMock()->refunds)->toHaveCount(2)
        ->and(afsubRow($uuid)->status)->toBe('ended');
});

it('ends access while the refund is unknown, and asks again with the same key and amount', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubMock()->nextRefund = OutcomeStatus::UNKNOWN;

    $first = afsubRefunds()->endNow($uuid, 'Timeout');
    $key = DB::table('afsub_refunds')->value('idempotency_key');
    afsubMock()->nextRefund = OutcomeStatus::CONFIRMED;
    afsubRefunds()->endNow($uuid, 'Again');

    expect($first->status)->toBe('unknown')
        ->and($first->revoked)->toBeTrue()
        ->and(DB::table('afsub_refunds')->value('idempotency_key'))->toBe($key)
        ->and(DB::table('afsub_refunds')->value('amount_minor'))->toBe(690)
        // The provider got the request once: the kernel never dispatches one key twice.
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('asks for a reason and refuses a subscription with nothing paid', function () {
    afsubManager();
    $open = afsubCheckout();

    expect(afsubRefusal(fn () => afsubRefunds()->endNow($open, '  ')))->toBe('reason_required')
        ->and(afsubRefusal(fn () => afsubRefunds()->endNow($open, 'x')))->toBe('nothing_to_refund')
        ->and(afsubRefusal(fn () => afsubRefunds()->endNow('00000000-0000-0000-0000-000000000000', 'x')))->toBe('not_found');
});

it('grants nothing for a payment that arrives after access was ended', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubMock()->subscriptions = []; // the provider refuses the cancel: billing goes on
    $receipt = afsubRefunds()->endNow($uuid, 'Ended');
    $allowances = count(afsubEvents(AllowanceContract::TYPE));
    $levels = count(afsubEvents(MembershipContract::TYPE));

    afsubAt('2027-02-06 10:00:00');
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['period_start' => '2027-02-06T09:59:00.000Z', 'period_end' => '2027-03-06T09:59:00.000Z',
        'occurred_at' => '2027-02-06T09:59:10.000Z']));
    afsubWebhook('evt_in_3', 'invoice.paid', afsubInvoice('in_3', $uuid, ['billing_reason' => 'cycle', 'period_start' => '2027-02-06T09:59:00.000Z',
        'period_end' => '2027-03-06T09:59:00.000Z', 'occurred_at' => '2027-02-06T09:59:20.000Z']));
    afsubDeliver();

    expect($receipt->providerCancel)->toBe('rejected')
        ->and(afsubPeriod('in_3')->status)->toBe('allocated')
        ->and(afsubRow($uuid)->status)->toBe('ended')
        ->and(afsubMember()->level)->toBeNull()
        ->and(afsubEvents(AllowanceContract::TYPE))->toHaveCount($allowances)
        ->and(afsubEvents(MembershipContract::TYPE))->toHaveCount($levels);
});

it('asks the provider again after a rejected cancel, with a new key, and not after a confirmed one', function () {
    $uuid = afsubRenewed();
    afsubManager();
    $remote = afsubMock()->subscriptions;
    afsubMock()->subscriptions = [];

    $rejected = afsubRefunds()->endNow($uuid, 'Ended');
    afsubMock()->subscriptions = $remote;
    $retried = afsubRefunds()->endNow($uuid, 'Again');
    $done = afsubRefunds()->endNow($uuid, 'Once more');
    $keys = collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->pluck('request.idempotency_key')->all();

    expect($rejected->providerCancel)->toBe('rejected')
        ->and($retried->providerCancel)->toBe('confirmed')
        ->and($done->providerCancel)->toBe('confirmed')
        ->and($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('refunds the pro-rata rest of the first period on a withdrawal in the window and ends access', function () {
    $uuid = afsubActive();
    afsubManager();
    afsubAt('2026-12-09 10:00:00');
    $due = Container::getInstance()->make(Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow::class)->proRata($uuid, '2026-12-08T09:59:00.000Z');

    $receipt = afsubRefunds()->withdraw($uuid, '2026-12-08T09:59:00.000Z', 'Withdrawal by e-mail');
    $refund = DB::table('afsub_refunds')->first();

    expect($due['refund_minor'])->toBeGreaterThan(0)->toBeLessThan(690)
        ->and($receipt->kind)->toBe('withdrawal')
        ->and($receipt->amountMinor)->toBe($due['refund_minor'])
        ->and($refund->withdrawn_at)->toBe('2026-12-08T09:59:00.000Z')
        ->and($refund->period_id)->toBe(afsubPeriod('in_1')->id)
        ->and(afsubRow($uuid)->revoke_reason)->toBe('withdrawn')
        ->and(afsubRow($uuid)->status)->toBe('ended');
});

it('refuses a withdrawal outside the window, in the future or under the content waiver', function () {
    $uuid = afsubActive();
    afsubManager();
    afsubAt('2026-12-25 10:00:00');

    expect(afsubRefusal(fn () => afsubRefunds()->withdraw($uuid, '2026-12-24T09:59:00.000Z', 'Late')))->toBe('withdrawal_closed')
        ->and(afsubRefusal(fn () => afsubRefunds()->withdraw($uuid, '2026-12-26T09:59:00.000Z', 'Future')))->toBe('invalid_withdrawal_time')
        ->and(afsubRefusal(fn () => afsubRefunds()->withdraw($uuid, 'yesterday', 'Bad')))->toBe('invalid_withdrawal_time')
        ->and(afsubMock()->refunds)->toBe([]);

    $this->app = afsubBoot(['withdrawal' => ['subscription_mode' => 'content', 'period_days' => 14, 'text_version' => '2026-12']]);
    $content = afsubActive();
    afsubManager();
    afsubAt('2026-12-08 10:00:00');

    expect(afsubRefusal(fn () => afsubRefunds()->withdraw($content, '2026-12-07T09:59:00.000Z', 'Waived')))->toBe('withdrawal_waived');
});

it('refuses a withdrawal of a period refunded in full already, and refunds nothing again', function () {
    $uuid = afsubActive();
    afsubManager();
    afsubAt('2026-12-08 10:00:00');
    afsubRefunds()->endNow($uuid, 'Refund');
    $before = DB::table('afsub_refunds')->first();

    expect(afsubRefusal(fn () => afsubRefunds()->withdraw($uuid, '2026-12-08T09:00:00.000Z', 'Withdrawal')))->toBe('refund_already_recorded')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->first())->toEqual($before);
});

it('refuses to refund the last invoice after a withdrawal refund of it, and refunds nothing again', function () {
    $uuid = afsubActive();
    afsubManager();
    afsubAt('2026-12-09 10:00:00');
    afsubRefunds()->withdraw($uuid, '2026-12-08T09:59:00.000Z', 'Withdrawal by e-mail');
    $before = DB::table('afsub_refunds')->first();

    expect(afsubRefusal(fn () => afsubRefunds()->endNow($uuid, 'Refund the rest')))->toBe('refund_already_recorded')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->first())->toEqual($before)
        ->and(trans('aFinaSubscriptions::global.refused_refund_already_recorded'))->not->toBe('aFinaSubscriptions::global.refused_refund_already_recorded');
});

it('needs the kernel refund key too when nothing is sent to the kernel: covered or already confirmed', function () {
    $uuid = afsubRenewed();
    afsubDashboardRefund('in_2', 690, 're_dash_all');
    afsubManager(['subscriptions_view', 'subscriptions_refund']);

    expect(afsubCaught(fn () => afsubRefunds()->endNow($uuid, 'Covered')))->toBeInstanceOf(Forbidden::class)
        ->and(afsubCaught(fn () => afsubRefunds()->withdraw($uuid, '2027-01-06T10:00:00.000Z', 'Covered')))->toBeInstanceOf(Forbidden::class)
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(DB::table('afsub_refunds')->count())->toBe(0)
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(0);

    $this->app = afsubBoot();
    $confirmed = afsubRenewed();
    afsubManager();
    afsubRefunds()->endNow($confirmed, 'Charged by mistake');
    DB::table('afsub_refunds')->update(['provider_cancel' => null]);
    afsubManager(['subscriptions_view', 'subscriptions_refund']);

    expect(afsubCaught(fn () => afsubRefunds()->endNow($confirmed, 'Again')))->toBeInstanceOf(Forbidden::class)
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1);
});

it('subtracts earlier refunds of the payment from the withdrawal entitlement', function () {
    $uuid = afsubActive();
    afsubManager();
    afsubAt('2026-12-09 10:00:00');
    $due = Container::getInstance()->make(Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow::class)->proRata($uuid, '2026-12-08T09:59:00.000Z');
    $period = afsubPeriod('in_1');
    afsubWebhook('evt_re_goodwill', 'refund.succeeded', ['payment_id' => 'pi_in_1', 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_in_1',
        'amount_minor' => 100, 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2026-12-09T09:00:00.000Z', 'refund_id' => 're_goodwill']);

    $receipt = afsubRefunds()->withdraw($uuid, '2026-12-08T09:59:00.000Z', 'Withdrawal by e-mail');

    expect($receipt->amountMinor)->toBe($due['refund_minor'] - 100)
        ->and(afsubMock()->refunds[0]['money']['amount_minor'])->toBe($due['refund_minor'] - 100);

    $this->app = afsubBoot();
    $other = afsubActive();
    afsubManager();
    afsubAt('2026-12-09 10:00:00');
    $due = Container::getInstance()->make(Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow::class)->proRata($other, '2026-12-08T09:59:00.000Z');
    $period = afsubPeriod('in_1');
    afsubWebhook('evt_re_goodwill', 'refund.succeeded', ['payment_id' => 'pi_in_1', 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_in_1',
        'amount_minor' => $due['refund_minor'], 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2026-12-09T09:00:00.000Z', 'refund_id' => 're_goodwill']);

    $covered = afsubRefunds()->withdraw($other, '2026-12-08T09:59:00.000Z', 'Withdrawal by e-mail');

    expect($covered->status)->toBe('covered')
        ->and($covered->amountMinor)->toBe(0)
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($other)->status)->toBe('ended');
});

it('still cancels a known provider subscription whose status has not arrived yet', function () {
    $uuid = afsubRenewed();
    // The invoice-paid event came before any subscription-state event: the reference is known, its status is not.
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['provider_status' => null]);
    afsubManager();

    $receipt = afsubRefunds()->endNow($uuid, 'Charged by mistake');

    expect($receipt->providerCancel)->toBe('confirmed')
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1)
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled');
});

it('keeps a newer attempt when a slow answer of the previous key arrives, and ends no access for it', function () {
    $uuid = afsubRenewed();
    afsubManager();
    $key = 'afsub:refund:' . afsubPeriod('in_2')->uuid;
    // While the provider answers key 1, a newer attempt renews the row with key 2 and records its own failure.
    afsubMock()->beforeRefundAnswer = static function () use ($key) {
        DB::table('afsub_refunds')->update(['attempt' => 2, 'idempotency_key' => $key . ':2', 'status' => 'failed', 'refund_id' => null]);
    };

    expect(afsubRefusal(fn () => afsubRefunds()->endNow($uuid, 'Slow')))->toBe('refund_superseded')
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['idempotency_key' => $key . ':2', 'status' => 'failed', 'refund_id' => null])
        ->and(afsubRow($uuid)->revoked_at)->toBeNull();
});

it('does not move a settled refund back to pending on a slow answer of the same key', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubMock()->beforeRefundAnswer = static function () {
        DB::table('afsub_refunds')->update(['status' => 'confirmed']);
    };

    $receipt = afsubRefunds()->endNow($uuid, 'Slow');

    expect($receipt->status)->toBe('confirmed')
        ->and(DB::table('afsub_refunds')->value('status'))->toBe('confirmed');
});

function afsubCancelHealth(): array
{
    $open = Container::getInstance()->make(Reads::class)->health()['open_refunds'];

    return [$open['cancel_pending'], $open['cancel_failed']];
}

function afsubCancelKeys(): array
{
    return collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->pluck('request.idempotency_key')->values()->all();
}

/** The provider subscription as a later read shows it. */
function afsubRemoteState(string $uuid, string $status, string $observedAt): void
{
    afsubMock()->subscriptions['sub_1'] = new SubscriptionState('sub_1', $status, $observedAt, 'prod_silver', 'price_silver_m', AFSUB_PERIOD_END,
        '2027-02-06T09:59:00.000Z', false, null, null, 'cus_1', $uuid);
}

it('settles a pending provider cancel when the canceled state arrives, and shows it as pending until then', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::PENDING;

    $receipt = afsubRefunds()->endNow($uuid, 'Ended');
    $pending = afsubCancelHealth();
    $page = Container::getInstance()->make(Reads::class)->member($uuid)['paid_periods'][1]['package_refund'];

    afsubWebhook('evt_sub_c', 'subscription.updated', afsubState($uuid, ['status' => 'canceled', 'occurred_at' => '2027-01-10T12:00:05.000Z']));
    afsubDeliver();

    expect($receipt->providerCancel)->toBe('pending')
        ->and($pending)->toBe([1, 0])
        ->and($page)->toMatchArray(['provider_cancel' => 'pending', 'cancel' => 'pending'])
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed')
        ->and(afsubCancelHealth())->toBe([0, 0]);
});

it('fails a pending provider cancel when the subscription still bills after the request, and asks again with a new key', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');

    // A change observed before the request says nothing about the cancel (the kernel publishes changes only).
    afsubWebhook('evt_sub_old', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'cancel_at_period_end' => true, 'occurred_at' => '2027-01-10T11:59:00.000Z']));
    afsubDeliver();
    $before = [(bool) afsubRow($uuid)->cancel_at_period_end, DB::table('afsub_refunds')->value('provider_cancel')];

    // The provider renewed it: still billing after the cancel was asked.
    afsubAt('2027-02-06 10:00:00');
    afsubWebhook('evt_sub_new', 'subscription.updated', afsubState($uuid, ['period_start' => '2027-02-06T09:59:00.000Z', 'period_end' => '2027-03-06T09:59:00.000Z',
        'occurred_at' => '2027-02-06T09:59:10.000Z']));
    afsubDeliver();
    $failed = DB::table('afsub_refunds')->value('provider_cancel');
    $health = afsubCancelHealth();
    $page = Container::getInstance()->make(Reads::class)->member($uuid)['paid_periods'][1]['package_refund'];

    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;
    $retried = afsubRefunds()->endNow($uuid, 'Again');
    $keys = afsubCancelKeys();

    expect($before)->toBe([true, 'pending'])
        ->and($failed)->toBe('failed')
        ->and($health)->toBe([0, 1])
        ->and($page['cancel'])->toBe('failed')
        ->and($retried->providerCancel)->toBe('confirmed')
        ->and($keys)->toHaveCount(2)
        ->and($keys[1])->not->toBe($keys[0])
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(2)
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('looks a pending provider cancel up once on a repeat: canceled confirms it, still billing after the request asks again', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');

    // The simulated provider applied the cancel already: the lookup confirms it and nothing is sent again.
    $confirmed = afsubRefunds()->endNow($uuid, 'Again')->providerCancel;
    $calls = count(afsubCancelKeys());

    DB::table('afsub_refunds')->update(['provider_cancel' => 'pending']);
    afsubRemoteState($uuid, 'active', '2027-01-10T12:01:00.000Z');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;
    $retried = afsubRefunds()->endNow($uuid, 'Once more')->providerCancel;

    expect($confirmed)->toBe('confirmed')
        ->and($calls)->toBe(1)
        ->and($retried)->toBe('confirmed')
        ->and(afsubCancelKeys())->toHaveCount(2)
        ->and(afsubCancelKeys()[1])->not->toBe(afsubCancelKeys()[0]);
});

it('keeps a provider cancel settled by a state applied during the call when the slower answer says pending', function () {
    $uuid = afsubRenewed();
    $row = afsubRow($uuid);
    $period = afsubPeriod('in_2');
    DB::table('afsub_refunds')->insert(['uuid' => 'cccccccc-0000-4000-8000-000000000001', 'subscription_id' => $row->id, 'period_id' => $period->id,
        'kind' => 'end_now', 'payment_id' => $period->payment_id, 'amount_minor' => 690, 'currency' => 'EUR', 'idempotency_key' => 'k1', 'reason' => 'r',
        'actor_id' => 'manager:1', 'status' => 'confirmed', 'provider_cancel' => 'requested', 'cancel_attempt' => 1, 'cancel_requested_at' => '2027-01-10T12:00:00.000Z']);

    Refunds::reconcileCancels((int) $row->id, 'canceled', '2027-01-10T12:00:01.000Z');
    $answer = (new ReflectionMethod(Refunds::class, 'answered'))->invoke(afsubRefunds(), DB::table('afsub_refunds')->first(), 1, '2027-01-10T12:00:00.000Z', 'pending');

    expect($answer)->toBe('confirmed')
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed');
});

it('shows a refund that failed after access ended and retries it once with a new key, never refunding twice', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    $first = afsubRefunds()->endNow($uuid, 'Ended');

    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');
    $reads = Container::getInstance()->make(Reads::class);
    $health = $reads->health()['open_refunds'];
    $page = $reads->member($uuid)['paid_periods'][1]['package_refund'];

    afsubMock()->nextRefund = OutcomeStatus::CONFIRMED;
    $retried = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);
    $again = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);

    expect($first->status)->toBe('pending')
        ->and($first->revoked)->toBeTrue()
        ->and($health)->toMatchArray(['count' => 0, 'failed' => 1])
        ->and($page)->toMatchArray(['status' => 'failed', 'failed_after_end' => true])
        ->and($retried->status)->toBe('confirmed')
        ->and($retried->amountMinor)->toBe(690)
        ->and($again->refundId)->toBe($retried->refundId)
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['attempt' => 2, 'reason' => 'Ended', 'status' => 'confirmed'])
        ->and(DB::table('afsub_refunds')->value('idempotency_key'))->toEndWith(':2')
        ->and(afsubMock()->refunds)->toHaveCount(2)
        ->and($reads->health()['open_refunds']['failed'])->toBe(0);
});

it('keeps access ended and says so when the retried refund fails again; a retry needs both refund keys', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');
    $period = afsubPeriod('in_2')->uuid;

    afsubManager(['subscriptions_view', 'subscriptions_refund']);
    $forbidden = afsubCaught(fn () => afsubRefunds()->retry($uuid, $period));
    afsubManager();
    afsubMock()->nextRefund = OutcomeStatus::REJECTED;

    expect($forbidden)->toBeInstanceOf(Forbidden::class)
        ->and(afsubRefusal(fn () => afsubRefunds()->retry($uuid, $period)))->toBe('refund_failed_after_end')
        ->and(afsubRefusal(fn () => afsubRefunds()->retry($uuid, '00000000-0000-0000-0000-000000000000')))->toBe('nothing_to_retry')
        ->and(afsubRow($uuid)->revoked_at)->not->toBeNull()
        ->and(Container::getInstance()->make(Reads::class)->health()['open_refunds']['failed'])->toBe(1);
});

it('still asks the provider to cancel on a retry whose refund fails again', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    $remote = afsubMock()->subscriptions;
    afsubMock()->subscriptions = [];
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');
    afsubMock()->subscriptions = $remote;
    afsubMock()->nextRefund = OutcomeStatus::REJECTED;

    expect(afsubRefusal(fn () => afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid)))->toBe('refund_failed_after_end')
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed')
        ->and(afsubCancelKeys())->toHaveCount(2);
});

it('fails an open cancel on a repeat when the provider still bills, whatever time its read carries', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    afsubRemoteState($uuid, 'active', '2027-01-06T09:59:10.000Z');
    afsubMock()->nextSubscriptionOutcome = OutcomeStatus::CONFIRMED;

    $retried = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);

    expect($retried->providerCancel)->toBe('confirmed')
        ->and(afsubCancelKeys())->toHaveCount(2)
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(2);
});

function afsubTickNow(): array
{
    return Container::getInstance()->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();
}

it('shows a provider cancel never asked after a refund ended access, the tick asks it once, and nothing goes out twice', function (string $stopBefore) {
    $uuid = afsubInterruptedRefund($stopBefore);
    $reads = Container::getInstance()->make(Reads::class);
    $health = $reads->health()['open_refunds'];
    $page = $reads->member($uuid)['paid_periods'][1]['package_refund'];
    $cancelsBefore = afsubCancelKeys();

    afsubAt('2027-01-10 12:01:00');
    $tick = afsubTickNow();
    $again = afsubTickNow();
    $retried = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);
    $refund = DB::table('afsub_refunds')->first();

    expect(afsubRow($uuid)->revoked_at)->toBe('2027-01-10T12:00:00.000Z')
        ->and($health)->toMatchArray(['cancel_unrequested' => 1, 'cancel_pending' => 0, 'cancel_failed' => 0])
        ->and($page)->toMatchArray(['provider_cancel' => null, 'cancel' => 'unrequested'])
        ->and($cancelsBefore)->toBe([])
        ->and($tick['cancels_resumed'])->toBe(1)
        ->and($again['cancels_resumed'])->toBe(0)
        ->and(afsubCancelKeys())->toHaveCount(1)
        ->and($refund)->toMatchObject(['provider_cancel' => 'confirmed', 'cancel_attempt' => 1, 'ended_access_at' => '2027-01-10T12:00:00.000Z'])
        ->and($retried->providerCancel)->toBe('confirmed')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        ->and($reads->health()['open_refunds']['cancel_unrequested'])->toBe(0);
})->with(['before the cancel was claimed' => 'provider_cancel', 'before the refund recorded the end of access' => 'ended_access_at']);

it('resumes an interrupted cancel once: a rejected answer waits for a Retry and is not asked again by the next tick', function () {
    $uuid = afsubInterruptedRefund();
    $remote = afsubMock()->subscriptions;
    afsubMock()->subscriptions = [];

    afsubTickNow();
    afsubTickNow();
    $rejected = afsubCancelKeys();
    $health = afsubCancelHealth();
    afsubMock()->subscriptions = $remote;
    $retried = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);

    expect($rejected)->toHaveCount(1)
        ->and($health)->toBe([0, 1])
        ->and($retried->providerCancel)->toBe('confirmed')
        ->and(afsubCancelKeys())->toHaveCount(2)
        ->and(afsubCancelKeys()[1])->not->toBe(afsubCancelKeys()[0])
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(2)
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('records an interrupted cancel of a subscription the provider canceled already as not needed, without a call', function () {
    $uuid = afsubInterruptedRefund();
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['provider_status' => 'canceled']);

    $tick = afsubTickNow();

    expect($tick['cancels_resumed'])->toBe(1)
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('not_needed')
        ->and(afsubCancelKeys())->toBe([]);
});

it('records a refund the kernel failed after it ended access from the tick, without asking for money', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');

    $tick = afsubTickNow();

    expect($tick['refunds_failed'])->toBe(1)
        ->and(afsubTickNow()['refunds_failed'])->toBe(0)
        ->and(DB::table('afsub_refunds')->value('status'))->toBe('failed')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('records a refund the kernel confirmed later from the tick, so it leaves the scan, and counts no failure', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    $request = afsubMock()->refunds[0];
    $period = afsubPeriod('in_2');
    afsubAt('2027-01-10 12:31:00');
    afsubWebhook('evt_rf_ok', 'refund.succeeded', ['payment_id' => 'pi_in_2', 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_in_2',
        'amount_minor' => $request['money']['amount_minor'], 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2027-01-10T12:30:00.000Z',
        'refund_id' => 're_mock_' . substr(hash('sha256', $request['idempotency_key']), 0, 16)]);

    $tick = afsubTickNow();

    expect($tick['refunds_failed'])->toBe(0)
        ->and(DB::table('afsub_refunds')->value('status'))->toBe('confirmed')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

/** A refund whose provider cancel was claimed at 12:00 but never sent: the process stopped in between. */
function afsubClaimedCancel(): string
{
    $uuid = afsubInterruptedRefund();
    DB::table('afsub_refunds')->update(['provider_cancel' => 'requested', 'cancel_attempt' => 1, 'cancel_requested_at' => '2027-01-10T12:00:00.000Z']);

    return $uuid;
}

it('leaves a freshly claimed cancel to its call, then recovers it once it is stale with one provider call', function () {
    $uuid = afsubClaimedCancel();

    afsubAt('2027-01-10 12:05:00');
    $fresh = afsubTickNow();
    $keysFresh = afsubCancelKeys();
    afsubAt('2027-01-10 12:20:00');
    $stale = afsubTickNow();
    $again = afsubTickNow();

    expect($fresh['cancels_resumed'])->toBe(0)
        ->and($keysFresh)->toBe([])
        ->and($stale['cancels_resumed'])->toBe(1)
        ->and($again['cancels_resumed'])->toBe(0)
        ->and(afsubCancelKeys())->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed')
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('confirms a stale claimed cancel without a call when the provider canceled already', function () {
    $uuid = afsubClaimedCancel();
    afsubRemoteState($uuid, 'canceled', '2027-01-10T12:10:00.000Z');
    afsubAt('2027-01-10 12:20:00');

    $tick = afsubTickNow();

    expect($tick['cancels_resumed'])->toBe(1)
        ->and(afsubCancelKeys())->toBe([])
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed');
});

it('asks a stale claimed cancel again with the same key when the provider cannot be read', function () {
    $uuid = afsubClaimedCancel();
    afsubMock()->subscriptions = [];
    afsubAt('2027-01-10 12:20:00');

    afsubTickNow();
    $after = afsubTickNow();

    expect(afsubCancelKeys())->toHaveCount(1)
        ->and($after['cancels_resumed'])->toBe(0)
        // Attempt 1 again: its key is afsub:refund_cancel:<uuid>:1, the one claimed before the stop.
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(1)
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->not->toBe('requested');
});

/** An earlier refund row of the subscription, on the first period, whose provider cancel stands at $cancel. */
function afsubSiblingRefund(string $uuid, ?string $cancel): void
{
    $period = afsubPeriod('in_1');
    DB::table('afsub_refunds')->insert(['uuid' => 'cccccccc-0000-4000-8000-000000000002', 'subscription_id' => afsubRow($uuid)->id, 'period_id' => $period->id,
        'kind' => 'withdrawal', 'payment_id' => $period->payment_id, 'amount_minor' => 100, 'currency' => 'EUR', 'idempotency_key' => 'k_sibling', 'reason' => 'r',
        'actor_id' => 'manager:1', 'status' => 'confirmed', 'provider_cancel' => $cancel, 'cancel_attempt' => 1, 'cancel_requested_at' => '2027-01-09T12:00:00.000Z',
        'ended_access_at' => '2027-01-09T12:00:00.000Z']);
}

it('sends no second provider cancel for a refund whose sibling row has one confirmed or open', function (string $sibling, int $calls, string $mine) {
    $uuid = afsubRenewed();
    afsubManager();
    afsubSiblingRefund($uuid, $sibling);
    afsubAt('2027-01-10 12:00:00');

    $receipt = afsubRefunds()->endNow($uuid, 'Ended');

    expect(afsubCancelKeys())->toHaveCount($calls)
        ->and($receipt->providerCancel)->toBe($mine)
        ->and(DB::table('afsub_refunds')->where('kind', 'withdrawal')->value('provider_cancel'))->toBe($sibling);
})->with([
    'confirmed' => ['confirmed', 0, 'not_needed'],
    'pending' => ['pending', 0, 'not_needed'],
    'requested' => ['requested', 0, 'not_needed'],
    'unknown' => ['unknown', 0, 'not_needed'],
    'failed asks' => ['failed', 1, 'confirmed'],
]);

it('does not resume an interrupted cancel from the tick when a sibling refund row has a confirmed one', function () {
    $uuid = afsubInterruptedRefund();
    afsubSiblingRefund($uuid, 'confirmed');
    afsubAt('2027-01-10 12:01:00');

    afsubTickNow();

    expect(afsubCancelKeys())->toBe([])
        ->and(DB::table('afsub_refunds')->where('kind', 'end_now')->value('provider_cancel'))->toBe('not_needed')
        ->and(Refunds::unrequestedCancels()->count())->toBe(0);
});

it('records a stale claimed cancel as unknown, for the operator, when its connection cannot be loaded', function () {
    $uuid = afsubClaimedCancel();
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['connection_id' => 'gone']);
    afsubAt('2027-01-10 12:20:00');

    afsubTickNow();

    expect(afsubCancelKeys())->toBe([])
        // Not error: the claimed send may have gone out, so a Retry keeps attempt 1 and its key.
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('unknown')
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(1)
        ->and(afsubCancelHealth())->toBe([0, 1]);
});

it('sends a stale claimed cancel again with its own key when the provider still bills (review r02b-b)', function () {
    $uuid = afsubClaimedCancel();
    afsubRemoteState($uuid, 'active', '2027-01-10T12:19:00.000Z');
    afsubAt('2027-01-10 12:20:00');

    afsubTickNow();

    // One call, on attempt 1: the key afsub:refund_cancel:<uuid>:1 claimed before the stop, not a new one.
    expect(afsubCancelKeys())->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->value('cancel_attempt'))->toBe(1)
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed');
});

it('keeps a claimed cancel open when a billing state arrives during its call, and a repeat sends nothing', function () {
    $uuid = afsubClaimedCancel();
    afsubAt('2027-01-10 12:05:00');
    afsubWebhook('evt_sub_during', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2027-01-10T12:04:00.000Z']));
    afsubDeliver();
    $during = DB::table('afsub_refunds')->value('provider_cancel');

    afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);

    expect($during)->toBe('requested')
        ->and(afsubCancelKeys())->toBe([])
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('requested');
});

it('lets only one of two ticks reclaim a stale claimed cancel: the later claim sees the renewed lease (review r02b-c)', function () {
    $uuid = afsubClaimedCancel();
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['connection_id' => 'gone']);
    afsubAt('2027-01-10 12:20:00');
    $read = DB::table('afsub_refunds')->first();
    // The other tick, holding the same stale read, reclaimed it first and is calling the provider now.
    DB::table('afsub_refunds')->update(['cancel_requested_at' => '2027-01-10T12:20:00.000Z']);

    $cancel = new ReflectionMethod(Refunds::class, 'cancel');
    $state = $cancel->invoke(afsubRefunds(), afsubRow($uuid), $read, 'tick');

    expect($state)->toBe('requested')
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['provider_cancel' => 'requested', 'cancel_attempt' => 1,
            'cancel_requested_at' => '2027-01-10T12:20:00.000Z'])
        ->and(afsubCancelKeys())->toBe([]);
});

it('asks a cancel recorded not needed for an open sibling once that sibling fails, still one per subscription (review r02b-c)', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubSiblingRefund($uuid, 'unknown');
    afsubAt('2027-01-10 12:00:00');
    $covered = afsubRefunds()->endNow($uuid, 'Ended')->providerCancel;
    $whileOpen = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid)->providerCancel;
    DB::table('afsub_refunds')->where('kind', 'withdrawal')->update(['provider_cancel' => 'failed']);

    $retried = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);
    $again = afsubRefunds()->retry($uuid, afsubPeriod('in_2')->uuid);

    expect($covered)->toBe('not_needed')
        ->and($whileOpen)->toBe('not_needed')
        ->and($retried->providerCancel)->toBe('confirmed')
        ->and($again->providerCancel)->toBe('confirmed')
        ->and(afsubCancelKeys())->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->where('kind', 'end_now')->value('cancel_attempt'))->toBe(1)
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('records the other refunds of the scan when one record cannot be read, and counts that one (review r02b-c)', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubSiblingRefund($uuid, 'confirmed');
    DB::table('afsub_refunds')->update(['status' => 'pending', 'refund_id' => 'rf_unreadable']);
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubRefunds()->endNow($uuid, 'Ended');
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');
    // The first record read, the sibling's (lower id), throws; later reads work.
    $reads = 0;
    Container::getInstance()->bind(Elcreator\aFina\Finance\Refunds\RefundQueries::class,
        static function () use (&$reads) {
            return $reads++ === 0 ? throw new RuntimeException('unreadable') : new Elcreator\aFina\Finance\Refunds\RefundQueries();
        });

    $tick = afsubTickNow();

    expect($tick['refunds_failed'])->toBe(1)
        ->and($tick['refund_lookups_failed'])->toBe(1)
        ->and(DB::table('afsub_refunds')->where('kind', 'end_now')->value('status'))->toBe('failed')
        ->and(DB::table('afsub_refunds')->where('kind', 'withdrawal')->value('status'))->toBe('pending');
});

it('offers Retry on the member page for a cancel left to a sibling once that sibling no longer covers it (review r02c-0)', function () {
    $uuid = afsubRenewed();
    afsubManager();
    afsubSiblingRefund($uuid, 'unknown');
    afsubAt('2027-01-10 12:00:00');
    afsubRefunds()->endNow($uuid, 'Ended');
    $reads = Container::getInstance()->make(Reads::class);
    $page = static fn () => $reads->member($uuid)['paid_periods'][1]['package_refund'];
    $covered = $page();
    DB::table('afsub_refunds')->where('kind', 'withdrawal')->update(['provider_cancel' => 'failed']);
    $uncovered = $page();
    afsubRemoteState($uuid, 'canceled', '2027-01-10T12:01:00.000Z');
    DB::table('afsub_subscriptions')->where('uuid', $uuid)->update(['provider_status' => 'canceled']);
    $canceled = $page();

    expect($covered)->toMatchArray(['provider_cancel' => 'not_needed', 'cancel' => null])
        ->and($uncovered)->toMatchArray(['provider_cancel' => 'not_needed', 'cancel' => 'uncovered'])
        ->and($canceled['cancel'])->toBeNull()
        ->and(afsubCancelKeys())->toBe([]);
});

it('keeps the cancel a reclaiming tick confirmed when the first call, past its lease, fails late with the same key (R02c)', function () {
    $uuid = afsubClaimedCancel();
    // The first call claimed attempt 1 at 12:00 and is still waiting for the provider.
    $first = DB::table('afsub_refunds')->first();
    $answered = new ReflectionMethod(Refunds::class, 'answered');
    $armed = true;
    // The first call throws while the tick's reclaimed call (same key, lease 12:20) is about to record its answer.
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$armed, $answered, $first) {
        if ($armed && str_starts_with($sql, 'update "afsub_refunds" set "provider_cancel"') && ($bindings[0] ?? null) === 'confirmed') {
            $armed = false;
            $answered->invoke(afsubRefunds(), $first, 1, '2027-01-10T12:00:00.000Z', 'error');
        }
    });
    afsubAt('2027-01-10 12:20:00');

    afsubTickNow();

    expect($armed)->toBeFalse()
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['provider_cancel' => 'confirmed', 'cancel_attempt' => 1])
        ->and(afsubCancelKeys())->toHaveCount(1)
        ->and(afsubCancelHealth())->toBe([0, 0]);
});

it('resumes the other cancels of the tick when one row throws, counts it, and resumes that one on the next tick (R02c)', function (string $mine, string $sibling, int $keys) {
    $uuid = $mine === 'unrequested' ? afsubInterruptedRefund() : afsubClaimedCancel();
    afsubSiblingRefund($uuid, 'requested');
    afsubAt('2027-01-10 12:20:00');
    // The first row of the pass (lower id, this one) throws on its claim; the sibling's stale claim comes after.
    $armed = true;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$armed) {
        if ($armed && str_starts_with($sql, 'update "afsub_refunds" set "provider_cancel"') && ($bindings[0] ?? null) === 'not_needed') {
            $armed = false;

            throw new RuntimeException('row broke');
        }
    });

    $tick = afsubTickNow();
    $siblingAfter = DB::table('afsub_refunds')->where('kind', 'withdrawal')->value('provider_cancel');
    $next = afsubTickNow();

    expect($tick)->toMatchArray(['cancels_resumed' => 1, 'cancel_resumes_failed' => 1])
        ->and($siblingAfter)->toBe($sibling)
        ->and($next)->toMatchArray(['cancels_resumed' => 1, 'cancel_resumes_failed' => 0])
        ->and(DB::table('afsub_refunds')->where('kind', 'end_now')->value('provider_cancel'))->toBeIn(['confirmed', 'not_needed'])
        ->and(afsubCancelKeys())->toHaveCount($keys);
})->with([
    'in the unrequested pass' => ['unrequested', 'confirmed', 1],
    // Its own stale claim still covers the sibling, which is recorded not needed; the next tick asks this one.
    'in the stale pass' => ['stale', 'not_needed', 1],
]);

it('bounds a pass by attempts and moves past rows that keep throwing on the next tick (R02c)', function (string $mine, ?string $sibling) {
    $uuid = $mine === 'unrequested' ? afsubInterruptedRefund() : afsubClaimedCancel();
    // An id no counter or attempt binding reaches, so the hook picks out only this row.
    DB::table('afsub_refunds')->update(['id' => 50]);
    afsubSiblingRefund($uuid, $sibling);
    afsubAt('2027-01-10 12:20:00');
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) {
        if (str_starts_with($sql, 'update "afsub_refunds" set "provider_cancel"') && in_array(50, $bindings, true)) {
            throw new RuntimeException('row broke');
        }
    });

    $refunds = afsubRefunds();
    // The failing row is first by id, so the bounded pass spends its one attempt on it and stops.
    $first = $refunds->resumeCancels(1);
    $stampedAt = DB::table('afsub_refunds')->where('id', 50)->value('cancel_resume_failed_at');
    $second = $refunds->resumeCancels(1);

    expect($first)->toBe(0)
        ->and($stampedAt)->not->toBeNull()
        ->and($second)->toBe(1)
        ->and($refunds->resumeFailures())->toBe(0)
        ->and(DB::table('afsub_refunds')->where('kind', 'withdrawal')->value('provider_cancel'))->not->toBe($sibling)
        ->and(DB::table('afsub_refunds')->where('id', 50)->value('provider_cancel'))->toBe($mine === 'unrequested' ? null : 'requested');
})->with([
    'in the unrequested pass' => ['unrequested', null],
    'in the stale pass' => ['stale', 'requested'],
]);

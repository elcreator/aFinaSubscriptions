<?php

use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFinaSubscriptions\Mail\Mailer;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/** Boots with recorded mails to member 42 (and the operator), the given mail switches on top. */
function afsubMailBoot(object $test, array $mails = []): void
{
    $test->app = afsubBoot(['mails' => $mails + ['enabled' => true, 'operator_email' => 'ops@example.test']]);
    $test->mailer = new class implements Mailer {
        public array $sent = [];

        public function send(string $to, string $subject, string $body): void
        {
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        }
    };
    $test->app->instance(Mailer::class, $test->mailer);
    $test->app->instance(Recipients::class, new class implements Recipients {
        public function email(string $environment, string $userId): ?string
        {
            return $userId === '42' ? 'member42@example.test' : null;
        }
    });
}

function afsubAdmin(): void
{
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
}

function afsubSendMails(): void
{
    Container::getInstance()->make(Mails::class)->deliver();
}

beforeEach(function () {
    afsubMailBoot($this);
});

it('tells the buyer of a confirmed full refund: amount, bank delay, access ended and the credits taken back', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAdmin();
    afsubAt('2026-12-10 12:00:00');
    Container::getInstance()->make(Refunds::class)->endNow($uuid, 'Mistake', 'manager', ['downloads' => 4]);
    afsubDeliver();
    afsubDeliver();
    afsubDeliver();
    afsubSendMails();

    expect($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['to'])->toBe('member42@example.test')
        ->and($this->mailer->sent[0]['subject'])->toBe('Your Silver, yearly refund')
        ->and($this->mailer->sent[0]['body'])->toContain('the full price')->toContain('69.00 EUR')->toContain('within 10 business days')
        ->toContain('Your access ended on 2026-12-10.')->toContain('4 downloads credits were taken back.');
});

it('applies the manager\'s credits and tells the buyer when the package refund got its kernel id only after the waiting window', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAdmin();
    afsubAt('2026-12-10 12:00:00');
    Container::getInstance()->make(Refunds::class)->endNow($uuid, 'Mistake', 'manager', ['downloads' => 4]);
    $refundId = DB::table('afsub_refunds')->value('refund_id');
    // As if the kernel's answer never came back: no id here yet, and the waiting window long gone.
    DB::table('afsub_refunds')->update(['refund_id' => null, 'status' => 'unknown', 'updated_at' => '2026-12-10 11:00:00']);
    afsubDeliver();
    afsubDeliver();
    afsubDeliver();
    afsubSendMails();

    expect(DB::table('afsub_refunds')->value('refund_id'))->toBe($refundId)
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['source' => 'package', 'status' => 'decided', 'revoke' => 4])
        ->and($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['body'])->toContain('4 downloads credits were taken back.');
});

it('tells the buyer of a partial refund without credits while they wait for the manager, and mails nothing for a dashboard refund', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAt('2027-01-06 10:00:00');
    afsubDashboardRefund('in_1', 900);
    afsubDeliver();
    afsubAdmin();
    Container::getInstance()->make(Refunds::class)->endNow($uuid, 'Rest');
    afsubDeliver();
    afsubDeliver();
    afsubSendMails();

    expect($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['body'])->toContain('part of the price')->toContain('60.00 EUR')->not->toContain('credits were taken back');
});

it('switches mails to members and operator alerts apart', function () {
    afsubMailBoot($this, ['member' => false]);
    $mails = Container::getInstance()->make(Mails::class);

    expect($mails->enabled(Mails::REFUNDED))->toBeFalse()->and($mails->enabled(Mails::DUNNING))->toBeFalse()
        ->and($mails->enabled(Mails::REFUND_FAILED))->toBeTrue()->and($mails->queue(1, Mails::REFUNDED, 'x'))->toBeFalse();

    afsubMailBoot($this, ['operator' => false]);
    $mails = Container::getInstance()->make(Mails::class);

    expect($mails->enabled(Mails::REFUNDED))->toBeTrue()->and($mails->enabled(Mails::CANCEL_FAILED))->toBeFalse()
        ->and($mails->alertOperator())->toBe(0);

    afsubMailBoot($this, ['enabled' => false]);

    expect(Container::getInstance()->make(Mails::class)->enabled(Mails::REFUNDED))->toBeFalse();
});

it('turns the member\'s withdrawal into a refund request with the consent and waiver evidence, once, and refunds nothing until a manager decides', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $refunds = Container::getInstance()->make(Refunds::class);

    $first = $refunds->requestWithdrawal($uuid, 42);
    $again = $refunds->requestWithdrawal($uuid, 42);
    $stored = DB::table('afina_refund_requests')->first();
    $evidence = json_decode((string) $stored->evidence, true);

    expect($again['request_id'])->toBe($first['request_id'])
        ->and($first)->toMatchArray(['status' => 'requested', 'currency' => 'EUR'])
        ->and($first['amount_minor'])->toBeGreaterThan(0)->toBeLessThan(690)
        ->and($stored)->toMatchObject(['reason_code' => 'withdrawal', 'requested_by' => 'customer', 'source' => 'afinasubscriptions', 'request_key' => 'withdrawal:' . $uuid])
        ->and($evidence)->toMatchArray(['waiver_acknowledged' => false, 'immediate_start_requested' => true, 'consent_mode' => 'service', 'consent_text_version' => '2026-12',
            'withdrawn_at' => '2026-12-08T10:00:00.000Z', 'subscription' => $uuid])
        ->and(json_encode($evidence))->not->toContain('@')
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(afsubRefusal(fn () => $refunds->requestWithdrawal($uuid, 43)))->toBe('not_found');

    // A repeat a day later, when the pro-rata amount is lower, still returns the request filed first.
    afsubAt('2026-12-09 10:00:00');

    expect($refunds->requestWithdrawal($uuid, 42))->toBe($first);

    $this->app = afsubBoot();
    $other = afsubActive();
    afsubAt('2026-12-30 10:00:00');

    expect(afsubRefusal(fn () => Container::getInstance()->make(Refunds::class)->requestWithdrawal($other, 42)))->toBe('withdrawal_closed');
});

it('records a withdrawal with nothing left to refund, once, for a manager to carry out without any refund', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    // The whole payment was refunded in the provider's dashboard already.
    $period = afsubPeriod('in_1');
    afsubWebhook('evt_dash', 'refund.succeeded', ['payment_id' => 'pi_in_1', 'payment_ref' => $period->payment_id, 'capture_id' => 'ch_in_1',
        'amount_minor' => 690, 'currency' => 'EUR', 'method' => 'card', 'occurred_at' => '2026-12-08T09:00:00.000Z', 'refund_id' => 're_dash_1']);
    afsubDeliver();
    $refunds = Container::getInstance()->make(Refunds::class);

    $first = $refunds->requestWithdrawal($uuid, 42);
    afsubAt('2026-12-09 10:00:00');
    $again = $refunds->requestWithdrawal($uuid, 42);

    expect($first)->toBe(['request_id' => null, 'status' => 'recorded', 'amount_minor' => 0, 'currency' => 'EUR', 'withdrawn_at' => '2026-12-08T10:00:00.000Z'])
        ->and($again)->toBe($first)
        ->and(DB::table('afina_refund_requests')->count())->toBe(0)
        ->and(DB::table('afsub_history')->where('kind', 'withdrawal')->count())->toBe(1)
        ->and(afsubRow($uuid)->status)->toBe('active');

    afsubAdmin();
    $refunds->withdraw($uuid, $first['withdrawn_at'], 'Withdrawal filed by the member');

    expect(afsubMock()->refunds)->toBe([])
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['status' => 'covered', 'amount_minor' => 0])
        ->and(afsubRow($uuid)->revoke_reason)->toBe('withdrawn');
});

it('mails nothing and keeps access when the provider refuses the refund of an approved withdrawal', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    afsubAdmin();
    afsubMock()->nextRefund = Elcreator\aFina\Finance\Data\OutcomeStatus::REJECTED;
    Container::getInstance()->make(RefundRequests::class)->approve($request['request_id'], 'manager:1', null, 'Withdrawal accepted');
    afsubDeliver();
    afsubSendMails();

    expect(afsubEvents('RefundRequestDecided')[0]->payload['refund_status'] ?? null)->toBe('failed')
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(DB::table('afsub_refunds')->count())->toBe(0)
        ->and($this->mailer->sent)->toBe([]);
});

it('refuses credits beyond the period\'s allowance or of a kind it has not before anything is refunded', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAdmin();
    $refunds = Container::getInstance()->make(Refunds::class);

    expect(afsubRefusal(fn () => $refunds->endNow($uuid, 'Mistake', 'manager', ['downloads' => 13])))->toBe('revoke_out_of_range')
        ->and(afsubRefusal(fn () => $refunds->endNow($uuid, 'Mistake', 'manager', ['uploads' => 1])))->toBe('revoke_out_of_range')
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($uuid)->status)->toBe('active');
});

it('ends access, stops billing and tells the buyer once a manager approves the withdrawal request', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    afsubAdmin();
    Container::getInstance()->make(RefundRequests::class)->approve($request['request_id'], 'manager:1', null, 'Withdrawal accepted');
    afsubDeliver();
    afsubDeliver();
    afsubDeliver();
    afsubSendMails();
    $refund = DB::table('afsub_refunds')->first();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'revoke_reason' => 'withdrawn'])
        ->and($refund)->toMatchObject(['kind' => 'withdrawal', 'idempotency_key' => 'afina.refund_request:' . $request['request_id'], 'provider_cancel' => 'confirmed'])
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'awaiting', 'proposed' => 0])
        ->and($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['subject'])->toBe('Your Silver, monthly refund request was approved')
        ->and($this->mailer->sent[0]['body'])->toContain(number_format($request['amount_minor'] / 100, 2) . ' EUR')->toContain('within 10 business days');
});

it('stops billing on an approved withdrawal when the period kept an earlier refund whose cancel did not go through, refunding nothing more', function (string $status, ?string $cancel) {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    $period = DB::table('afsub_periods')->where('subscription_id', afsubRow($uuid)->id)->where('amount_minor', '>', 0)->orderByDesc('id')->first();
    DB::table('afsub_refunds')->insert(['uuid' => 'earlier-refund', 'subscription_id' => $period->subscription_id, 'period_id' => $period->id, 'kind' => 'end_now',
        'payment_id' => $period->payment_id, 'due_minor' => 100, 'amount_minor' => 100, 'currency' => $period->currency, 'attempt' => 1,
        'idempotency_key' => 'afsub:refund:' . $period->uuid . ':1', 'reason' => 'Earlier', 'actor_id' => 'manager:1', 'status' => $status,
        'provider_cancel' => $cancel, 'cancel_attempt' => $cancel === null ? 0 : 1, 'created_at' => '2026-12-08 09:00:00', 'updated_at' => '2026-12-08 09:00:00']);
    afsubAdmin();
    Container::getInstance()->make(RefundRequests::class)->approve($request['request_id'], 'manager:1', null, 'Withdrawal accepted');
    afsubDeliver();
    afsubDeliver();
    afsubDeliver();

    expect(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'revoke_reason' => 'withdrawn'])
        ->and(afsubMock()->subscriptions['sub_1']->status)->toBe('canceled')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->get()->all())->toHaveCount(1)
        ->and(DB::table('afsub_refunds')->first())->toMatchObject(['uuid' => 'earlier-refund', 'status' => $status, 'provider_cancel' => 'confirmed']);
})->with([
    'refund failed, cancel never asked' => ['failed', null],
    'cancel rejected' => ['confirmed', 'rejected'],
]);

it('counts a refund the kernel recorded under another key as outside at once while the period\'s own refund still waits for its id', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    $period = DB::table('afsub_periods')->where('subscription_id', afsubRow($uuid)->id)->where('amount_minor', '>', 0)->orderByDesc('id')->first();
    DB::table('afsub_refunds')->insert(['uuid' => 'open-refund', 'subscription_id' => $period->subscription_id, 'period_id' => $period->id, 'kind' => 'end_now',
        'payment_id' => $period->payment_id, 'due_minor' => 100, 'amount_minor' => 100, 'currency' => $period->currency, 'attempt' => 1,
        'idempotency_key' => 'afsub:refund:' . $period->uuid . ':1', 'reason' => 'Open', 'actor_id' => 'manager:1', 'status' => 'intent',
        'created_at' => '2026-12-08 10:00:00', 'updated_at' => '2026-12-08 10:00:00']);
    afsubAdmin();
    Container::getInstance()->make(RefundRequests::class)->approve($request['request_id'], 'manager:1', null, 'Withdrawal accepted');
    afsubDeliver();
    afsubDeliver();

    expect(DB::table('afsub_revocations')->first())->toMatchObject(['source' => 'outside', 'status' => 'awaiting'])
        ->and(DB::table('afsub_refunds')->where('uuid', 'open-refund')->value('refund_id'))->toBeNull()
        ->and(DB::table('afina_deliveries')->where('consumer_id', 'afinasubscriptions/test/refunds.v1')->pluck('status')->unique()->all())->toBe(['succeeded']);
});

it('fails visibly on an approved decision a minimisation policy stripped of the refund status, and passes a rejected one without it', function () {
    $subscriber = $this->app->make(Elcreator\aFina\Events\SubscriptionRegistry::class)->subscriber('afinasubscriptions/test/refunds.v1');
    $event = static fn (array $payload) => new Elcreator\aFina\Events\IntegrationEvent(Elcreator\aFina\Events\IntegrationEvent::newId(),
        Elcreator\aFina\Finance\Events\RefundRequestEvents::DECIDED, 1, 'afina', 'refund_request', 'rq_1', null, '2026-12-08T10:00:00.000Z',
        '2026-12-08T10:00:00.000Z', Elcreator\aFina\Events\IntegrationEvent::newId(), null, $payload + ['request_id' => 'rq_1', 'payment_id' => 'pay_none',
            'amount_minor' => 100, 'currency' => 'EUR', 'reason_code' => 'withdrawal', 'source' => 'afinasubscriptions', 'environment' => 'test']);

    $error = afsubCaught(fn () => $subscriber->handle($event(['decision' => 'approved', 'refund_id' => 're_1'])));

    expect(afsubCaught(fn () => $subscriber->handle($event(['decision' => 'approved', 'refund_status' => 'confirmed'])))->getMessage())->toContain('lacks refund_id')
        ->and($error)->toBeInstanceOf(Elcreator\aFina\Delivery\PermanentIntegrationException::class)
        ->and($error->getMessage())->toContain('lacks refund_status')
        ->and($subscriber->handle($event(['decision' => 'rejected']))->receipt)->toBe(['skipped' => 'not_a_period']);
});

it('tells the buyer the manager\'s reason when the withdrawal request is rejected, and keeps access', function () {
    $uuid = afsubActive();
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    afsubAdmin();
    Container::getInstance()->make(RefundRequests::class)->reject($request['request_id'], 'manager:1', 'The withdrawal period had ended.');
    afsubDeliver();
    afsubSendMails();

    expect(afsubRow($uuid)->status)->toBe('active')
        ->and($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['subject'])->toBe('Your Silver, monthly refund request')
        ->and($this->mailer->sent[0]['body'])->toContain('was not approved')->toContain('Reason: The withdrawal period had ended.');
});

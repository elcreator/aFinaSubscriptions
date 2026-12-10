<?php

use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Mail\Mailer;
use Elcreator\aFinaSubscriptions\Mail\MailNotSent;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Ticker;
use Illuminate\Support\Facades\DB;

/** Records mails instead of sending them; fails while $fail is set. */
final class AfsubFakeMailer implements Mailer
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];

    public bool $fail = false;

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->fail) {
            throw new MailNotSent('smtp_down');
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }
}

final class AfsubFakeRecipients implements Recipients
{
    public function email(string $environment, string $userId): ?string
    {
        return $userId === '42' ? 'member42@example.test' : null;
    }
}

beforeEach(function () {
    $this->app = afsubBoot(['mails' => ['enabled' => true, 'dunning_days' => [0, 3], 'account_url' => 'https://site.example.test/account']]);
    $this->mailer = new AfsubFakeMailer();
    $this->app->instance(Mailer::class, $this->mailer);
    $this->app->instance(Recipients::class, new AfsubFakeRecipients());
});

function afsubTick(): array
{
    return Illuminate\Container\Container::getInstance()->make(Ticker::class)->run();
}

/** An active subscription whose renewal failed on 2027-01-06 09:59 and that the provider now reports past due. */
function afsubPastDue(): string
{
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_fail_1', 'invoice.payment_failed', ['payment_id' => 'pi_in_2', 'invoice_id' => 'in_2', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-01-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T09:59:00.000Z']);
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();

    return $uuid;
}

function afsubMails(string $kind): array
{
    return DB::table('afsub_mails')->where('kind', $kind)->orderBy('id')->get(['ref', 'status'])->map(static fn ($m) => [$m->ref, $m->status])->all();
}

it('sends the dunning mails of day 0 and day 3 once each', function () {
    afsubPastDue();
    $day0 = afsubTick();
    $repeat = afsubTick();
    afsubAt('2027-01-08 10:00:00');
    $early = afsubTick();
    afsubAt('2027-01-09 10:00:00');
    $day3 = afsubTick();
    afsubTick();

    expect($day0)->toMatchArray(['mails_queued' => 1, 'mailed' => 1])
        ->and($repeat)->toMatchArray(['mails_queued' => 0, 'mailed' => 0])
        ->and($early['mails_queued'])->toBe(0)
        ->and($day3)->toMatchArray(['mails_queued' => 1, 'mailed' => 1])
        ->and(afsubMails('dunning'))->toBe([['2027-01-06T09:59:00.000Z#0', 'sent'], ['2027-01-06T09:59:00.000Z#3', 'sent']])
        ->and($this->mailer->sent)->toHaveCount(2)
        ->and($this->mailer->sent[0]['to'])->toBe('member42@example.test')
        ->and($this->mailer->sent[0]['body'])->toContain('Silver, monthly')->toContain('2027-01-13')->toContain('https://site.example.test/account');
});

it('sends only the latest due dunning day after missed ticks, and none after the member paid', function () {
    $uuid = afsubPastDue();
    afsubAt('2027-01-10 10:00:00');
    afsubTick();

    expect(afsubMails('dunning'))->toBe([['2027-01-06T09:59:00.000Z#3', 'sent']]);

    $this->app = afsubBoot(['mails' => ['dunning_days' => [0, 3]]]);
    $this->app->instance(Mailer::class, $this->mailer = new AfsubFakeMailer());
    $this->app->instance(Recipients::class, new AfsubFakeRecipients());
    $paid = afsubPastDue();
    $this->mailer->fail = true;
    afsubTick();
    afsubAt('2027-01-06 12:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $paid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T11:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($paid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-06T11:59:10.000Z']));
    afsubDeliver();
    $this->mailer->fail = false;
    afsubTick();

    expect(afsubRow($paid)->status)->toBe('active')
        ->and(afsubMails('dunning'))->toBe([['2027-01-06T09:59:00.000Z#0', 'skipped']])
        ->and($this->mailer->sent)->toBe([]);
});

it('sends only the latest dunning mail when an outage spans two due days', function () {
    afsubPastDue();
    $this->mailer->fail = true;
    afsubTick();
    afsubAt('2027-01-09 10:00:00');
    afsubTick();
    $this->mailer->fail = false;
    afsubAt('2027-01-09 12:00:00');
    afsubTick();

    expect(afsubMails('dunning'))->toBe([['2027-01-06T09:59:00.000Z#0', 'skipped'], ['2027-01-06T09:59:00.000Z#3', 'sent']])
        ->and($this->mailer->sent)->toHaveCount(1);
});

it('sends day 0 once when the failed attempt is reported after the past-due state, with an earlier time', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();
    afsubTick();
    afsubWebhook('evt_fail_1', 'invoice.payment_failed', ['payment_id' => 'pi_in_2', 'invoice_id' => 'in_2', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-01-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T09:58:00.000Z']);
    afsubDeliver();
    afsubTick();

    expect(afsubRow($uuid)->past_due_since)->toBe('2027-01-06T09:58:00.000Z')
        ->and(afsubMails('dunning'))->toBe([['2027-01-06T09:59:10.000Z#0', 'sent']])
        ->and($this->mailer->sent)->toHaveCount(1);
});

it('starts a new dunning series after a recovery', function () {
    $uuid = afsubPastDue();
    afsubTick();
    afsubAt('2027-01-07 10:00:00');
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['billing_reason' => 'cycle', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-07T09:59:00.000Z']));
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['period_start' => AFSUB_PERIOD_END, 'period_end' => '2027-02-06T09:59:00.000Z',
        'occurred_at' => '2027-01-07T09:59:10.000Z']));
    afsubDeliver();
    afsubAt('2027-02-06 10:00:00');
    afsubWebhook('evt_fail_2', 'invoice.payment_failed', ['payment_id' => 'pi_in_3', 'invoice_id' => 'in_3', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'next_attempt_at' => '2027-02-09T09:59:00.000Z', 'failure_code' => 'card_declined', 'occurred_at' => '2027-02-06T09:59:00.000Z']);
    afsubWebhook('evt_sub_4', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => '2027-02-06T09:59:00.000Z',
        'period_end' => '2027-03-06T09:59:00.000Z', 'occurred_at' => '2027-02-06T09:59:10.000Z']));
    afsubDeliver();
    afsubTick();

    expect(afsubMails('dunning'))->toBe([['2027-01-06T09:59:00.000Z#0', 'sent'], ['2027-02-06T09:59:00.000Z#0', 'sent']]);
});

it('confirms a cancel at the period end once per cancellation', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubTick();
    afsubTick();
    afsubSubscriptions()->resume($uuid, 'u');
    afsubDeliver();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubTick();

    expect(array_column(afsubMails('cancel'), 1))->toBe(['sent', 'sent'])
        ->and($this->mailer->sent)->toHaveCount(2)
        ->and($this->mailer->sent[0]['body'])->toContain('2027-01-06');
});

it('skips a cancel confirmation still pending when the cancel was taken back and made again', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubSubscriptions()->resume($uuid, 'u');
    afsubDeliver();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    afsubTick();

    expect(array_column(afsubMails('cancel'), 1))->toBe(['skipped', 'sent'])
        ->and($this->mailer->sent)->toHaveCount(1);
});

it('keeps a mail pending with a back-off while the mailer fails, then sends it once', function () {
    afsubPastDue();
    $this->mailer->fail = true;
    afsubTick();
    $failed = DB::table('afsub_mails')->first();
    $this->mailer->fail = false;
    afsubTick();
    $stillWaiting = count($this->mailer->sent);
    afsubAt('2027-01-06 10:02:00');
    afsubTick();

    expect($failed)->toMatchObject(['status' => 'pending', 'attempts' => 1, 'error' => 'smtp_down'])
        ->and($stillWaiting)->toBe(0)
        ->and($this->mailer->sent)->toHaveCount(1)
        ->and(DB::table('afsub_mails')->value('status'))->toBe('sent');
});

it('sends the consent confirmation itself, once, and keeps R01 outbox pending while the mail fails', function () {
    aFinaSubscriptionsServiceProvider::listenForConsents($this->app);
    $this->mailer->fail = true;
    $uuid = afsubActive();
    $pending = DB::table('afsub_consents')->first();

    $this->mailer->fail = false;
    afsubAt('2026-12-06 10:05:00');
    afsubTick();
    afsubTick();
    $consent = DB::table('afsub_consents')->first();
    $order = DB::table('afsub_periods')->where('invoice_ref', 'in_1')->value('order_id');

    expect($pending->announced_at)->toBeNull()
        ->and($pending->announce_error)->toBe(MailNotSent::class)
        ->and($consent->announced_at)->not->toBeNull()
        ->and(afsubMails('consent'))->toBe([['consent', 'sent']])
        ->and($this->mailer->sent)->toHaveCount(1)
        ->and($this->mailer->sent[0]['body'])->toContain('within 14 days')->toContain('2026-12')->toContain((string) $order)
        ->and($this->mailer->sent[0]['body'])->toContain('2026-12-06 09:58 UTC');
});

it('registers no consent listener when mails are off', function () {
    $this->app = afsubBoot(['mails' => ['enabled' => false]]);
    aFinaSubscriptionsServiceProvider::listenForConsents($this->app);

    expect($this->app['events']->hasListeners(Elcreator\aFinaSubscriptions\Withdrawal\Consents::RECORDED_EVENT))->toBeFalse();
});

/** Boots with an operator address and manager URL, the fakes bound again. */
function afsubOperatorBoot(object $test, array $mails = []): void
{
    $test->app = afsubBoot(['mails' => $mails + ['enabled' => true, 'operator_email' => 'ops@example.test', 'manager_url' => 'https://site.example.test/manager']]);
    $test->mailer = new AfsubFakeMailer();
    $test->app->instance(Mailer::class, $test->mailer);
    $test->app->instance(Recipients::class, new AfsubFakeRecipients());
}

function afsubOperatorMails(AfsubFakeMailer $mailer): array
{
    return array_values(array_filter($mailer->sent, static fn ($m) => $m['to'] === 'ops@example.test'));
}

it('mails the operator once per failed provider cancel attempt, with the member page and no member e-mail', function () {
    afsubOperatorBoot($this);
    $uuid = afsubInterruptedRefund();
    afsubMock()->subscriptions = [];

    afsubTick();
    afsubTick();
    $first = afsubOperatorMails($this->mailer);
    Illuminate\Container\Container::getInstance()->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class)->retry($uuid, afsubPeriod('in_2')->uuid);
    afsubTick();
    $mails = DB::table('afsub_mails')->where('kind', 'cancel_failed')->orderBy('id')->get();

    expect($first)->toHaveCount(1)
        ->and($first[0]['subject'])->toContain('Provider cancel failed')
        ->and($first[0]['body'])->toContain('https://site.example.test/manager/modules/' . md5('aFinaSubscriptions') . '?member=' . $uuid)
        ->and($first[0]['body'])->toContain('rejected')
        ->and($first[0]['body'])->not->toContain('member42@')
        ->and(afsubOperatorMails($this->mailer))->toHaveCount(2)
        ->and($mails->pluck('status')->all())->toBe(['sent', 'sent'])
        ->and(collect($this->mailer->sent)->where('to', 'member42@example.test')->count())->toBe(0);
});

it('mails the operator once when a refund fails after it ended access, through the site sender by default', function () {
    afsubOperatorBoot($this, ['operator_email' => '']);
    AfsubTestCore::$config['emailsender'] = 'sender@example.test';
    $uuid = afsubRenewed();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = Elcreator\aFina\Finance\Data\OutcomeStatus::PENDING;
    Illuminate\Container\Container::getInstance()->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class)->endNow($uuid, 'Ended');
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');

    afsubTick();
    afsubTick();
    $sent = array_values(array_filter($this->mailer->sent, static fn ($m) => $m['to'] === 'sender@example.test'));
    AfsubTestCore::$config = [];

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['subject'])->toContain('Refund failed')
        ->and($sent[0]['body'])->toContain('expired_card')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('skips an operator mail whose failed attempt was settled before it went out', function () {
    afsubOperatorBoot($this);
    $uuid = afsubInterruptedRefund();
    $remote = afsubMock()->subscriptions;
    afsubMock()->subscriptions = [];
    $this->mailer->fail = true;
    afsubTick();
    afsubMock()->subscriptions = $remote;
    Illuminate\Container\Container::getInstance()->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class)->retry($uuid, afsubPeriod('in_2')->uuid);
    $this->mailer->fail = false;
    afsubAt('2027-01-10 14:00:00');
    afsubTick();

    expect(afsubOperatorMails($this->mailer))->toBe([])
        ->and(DB::table('afsub_mails')->where('kind', 'cancel_failed')->value('status'))->toBe('skipped');
});

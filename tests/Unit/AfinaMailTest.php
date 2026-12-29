<?php

use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\BuyerMail\SiteHtmlMail;
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Mail\EvoMailLogGuard;
use Elcreator\aFinaSubscriptions\Mail\Mailer;
use Elcreator\aFinaSubscriptions\Mail\MailNotSent;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Privacy\SubjectListener;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Ticker;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\NullLogger;

/** The mails without a mailer of the site: through aFina's PackageMails, else as HTML through evo()->sendmail(). */

const AFSUB_OLD_KERNEL = 'aFina without PackageMails';

$noPackageMails = fn (): bool => !class_exists(PackageMails::class);

if (class_exists(PackageMails::class)) {
    // The kernel's own fakes of a mail server and of the CMS around it.
    defined('EVO_MANAGER_PATH') || define('EVO_MANAGER_PATH', AFSUB_TEST_ROOT . '/manager/');
    require_once AFSUB_AFINA_PATH . '/tests/buyermail.php';
}

/** Boots without a mailer of the site; with aFina's transport when it has one and $afina is on. */
function afsubTransportBoot(object $test, array $config = [], bool $afina = true): void
{
    $test->app = afsubBoot($config + ['mails' => ['enabled' => true, 'operator_email' => 'ops@example.test', 'dunning_days' => [0, 3]]]);
    $test->app->instance(Recipients::class, new class implements Recipients {
        public function email(string $environment, string $userId): ?string
        {
            return $userId === '42' ? 'member42@example.test' : null;
        }
    });

    if ($afina && class_exists(PackageMails::class)) {
        $test->cms = new AfinaMailCms();
        $test->app->instance(PackageMails::class, new PackageMails(new SiteHtmlMail(static fn () => $test->cms), new NullLogger()));
    }
}

/** Queues and sends a cancel confirmation of an active subscription. */
function afsubCancelMail(): string
{
    $uuid = afsubActive();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();

    return $uuid;
}

function afsubDeliverMails(): int
{
    return Container::getInstance()->make(Mails::class)->deliver();
}

/** @return list<object> aFina's records */
function afsubMailLog(): array
{
    return DB::table('afina_package_mails')->orderBy('id')->get()->all();
}

/** The member's refund request, turned down with a reason. */
function afsubRejected(string $reason): void
{
    $uuid = afsubActive();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    afsubAt('2026-12-08 10:00:00');
    $request = Container::getInstance()->make(Refunds::class)->requestWithdrawal($uuid, 42);
    Container::getInstance()->make(RefundRequests::class)->reject($request['request_id'], 'manager:1', $reason);
    afsubDeliver();
}

/** Runs $then once, right after the first query that contains $needle. */
function afsubAfterSql(string $needle, Closure $then): void
{
    $armed = true;
    DB::connection()->listen(static function ($query) use (&$armed, $needle, $then) {
        if ($armed && str_contains($query->sql, $needle)) {
            $armed = false;
            $then();
        }
    });
}

function afsubEraseMember(): void
{
    Container::getInstance()['config']->set(SharedSubject::SETTING, true);
    Container::getInstance()['events']->dispatch(SubjectListener::EVENT, [['action' => 'erase', 'subject' => SharedSubject::subject(null, '42', []),
        'dry_run' => false, 'actor' => 'admin:1', 'reason' => 'Art. 17 request', 'erasure_id' => 'er-1']]);
}

const AFSUB_CLAIM = 'update "afsub_mails" set "attempts"';

beforeEach(function () {
    $this->pepper = getenv('AFINA_ERASURE_PEPPER');
    putenv('AFINA_ERASURE_PEPPER=' . base64_encode(str_repeat('p', 32)));
    AfsubTestCore::$mails = [];
    AfsubTestCore::$mailResult = true;
    afsubTransportBoot($this);
});

afterEach(function () {
    putenv($this->pepper === false ? 'AFINA_ERASURE_PEPPER' : "AFINA_ERASURE_PEPPER={$this->pepper}");
});

it('sends a member mail through aFina, recorded by the number of its row and without an order', function () {
    afsubCancelMail();

    expect(afsubDeliverMails())->toBe(1)
        ->and(AfsubTestCore::$mails)->toBe([])
        ->and($this->cms->smtp->text())->toContain('<member42@example.test>')->toContain('multipart/alternative')
        ->and(afsubMailLog())->toHaveCount(1)
        ->and(afsubMailLog()[0])->toMatchObject(['package' => 'aFinaSubscriptions', 'kind' => 'cancel', 'audience' => 'member', 'environment' => 'test',
            'reference' => (string) DB::table('afsub_mails')->value('id'), 'local_id' => null, 'outcome' => 'sent', 'address_masked' => 'm***@example.test'])
        ->and(afsubMailLog()[0]->address_hash)->not->toBeNull();
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('marks a mail to the operator as one', function () {
    afsubInterruptedRefund();
    afsubMock()->subscriptions = [];
    $this->app->make(Ticker::class)->run();
    $log = array_values(array_filter(afsubMailLog(), static fn ($r) => $r->kind === 'cancel_failed'));

    expect($log)->toHaveCount(1)
        ->and($log[0])->toMatchObject(['audience' => 'operator', 'outcome' => 'sent'])
        ->and($this->cms->smtp->text())->toContain('<ops@example.test>');
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('keeps a mail pending with the code and the back-off of today, and sends it later', function (array $answers, string $outcome, string $code) {
    afsubCancelMail();
    $this->cms->smtp = new AfinaFakeSmtp($answers);

    expect(afsubDeliverMails())->toBe(0)
        ->and(DB::table('afsub_mails')->first())->toMatchObject(['status' => 'pending', 'attempts' => 1, 'error' => $code, 'sent_at' => null]);

    $this->cms->smtp = new AfinaFakeSmtp();
    $early = afsubDeliverMails();
    afsubAt('2026-12-06 11:00:00');

    expect($early)->toBe(0)
        ->and(afsubDeliverMails())->toBe(1)
        ->and(DB::table('afsub_mails')->first())->toMatchObject(['status' => 'sent', 'error' => null])
        ->and(array_column(afsubMailLog(), 'outcome'))->toBe([$outcome, 'sent']);
})->with([
    'the answer got lost' => [['.' => ''], 'unconfirmed', 'SMTP_NO_ANSWER'],
    'refused' => [['RCPT' => "451 later\r\n"], 'failed', 'SENDMAIL_FAILED'],
])->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('keeps the consent confirmation and its outbox pending until it is sent, with its order', function (array $answers) {
    aFinaSubscriptionsServiceProvider::listenForConsents($this->app);
    $this->cms->smtp = new AfinaFakeSmtp($answers);
    afsubActive();
    $pending = DB::table('afsub_consents')->first();

    $this->cms->smtp = new AfinaFakeSmtp();
    afsubAt('2026-12-06 10:05:00');
    $this->app->make(Ticker::class)->run();
    $this->app->make(Ticker::class)->run();
    $period = afsubPeriod('in_1');

    expect($pending->announced_at)->toBeNull()
        ->and($pending->announce_error)->toBe(MailNotSent::class)
        ->and(DB::table('afsub_consents')->value('announced_at'))->not->toBeNull()
        ->and(DB::table('afsub_mails')->where('kind', 'consent')->pluck('status')->all())->toBe(['sent'])
        ->and(afsubMailLog())->toHaveCount(2)
        ->and(afsubMailLog()[1])->toMatchObject(['kind' => 'consent', 'outcome' => 'sent', 'source' => $period->order_source, 'local_type' => $period->order_type, 'local_id' => $period->order_id]);
})->with(['the answer got lost' => [['.' => '']], 'refused' => [['RCPT' => "550 no\r\n"]]])->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('sends the consent confirmation without an order when the order is not known for sure', function (array $order) {
    aFinaSubscriptionsServiceProvider::listenForConsents($this->app);
    afsubAfterSql('insert or ignore into "afsub_mails"', static fn () => DB::table('afsub_consents')->update($order));
    afsubActive();

    expect(afsubMailLog())->toHaveCount(1)
        ->and(afsubMailLog()[0])->toMatchObject(['kind' => 'consent', 'outcome' => 'sent', 'source' => null, 'local_id' => null]);
})->with(['another writer' => [['order_source' => 'shop-of-the-site']], 'a malformed id' => [['order_id' => '']]])->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('keeps a mail sent when aFina cannot record it', function () {
    Schema::drop('afina_package_mails');
    afsubCancelMail();

    expect(afsubDeliverMails())->toBe(1)
        ->and(DB::table('afsub_mails')->first())->toMatchObject(['status' => 'sent', 'error' => null])
        ->and($this->cms->smtp->text())->toContain('<member42@example.test>');
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('gives a mailer of the site the plain text, and aFina neither sends nor records', function () {
    AfsubTestCore::$config['site_name'] = 'Tom & Jo';
    $mailer = new class implements Mailer {
        public array $sent = [];

        public function send(string $to, string $subject, string $body): void
        {
            $this->sent[] = $body;
        }
    };
    $this->app->instance(Mailer::class, $mailer);
    afsubRejected("Too <late>\nsorry");
    afsubDeliverMails();

    expect($mailer->sent)->toHaveCount(1)
        ->and($mailer->sent[0])->toContain("at Tom & Jo was not approved.\n\nReason: Too <late>\nsorry")
        ->and(class_exists(PackageMails::class) ? afsubMailLog() : [])->toBe([]);
});

it('escapes a reason, a plan title and the site name', function (bool $afina) {
    if ($afina && !class_exists(PackageMails::class)) {
        $this->markTestSkipped(AFSUB_OLD_KERNEL);
    }

    $plans = afsubConfig()['plans'];
    $plans['silver-monthly']['title'] = 'Silver <i>plan</i>';
    afsubTransportBoot($this, ['plans' => $plans], $afina);
    AfsubTestCore::$config['site_name'] = 'Tom & "Jo"';
    afsubRejected("<script>x</script>\nsee https://a.test/?a=1&b=2");
    afsubDeliverMails();
    $html = $afina ? '' : AfsubTestCore::$mails[0]['body'];

    if ($afina) {
        expect(preg_match('~text/html.*?base64\s+([A-Za-z0-9+/=\s]+)~s', $this->cms->smtp->text(), $part))->toBe(1);
        $html = (string) base64_decode($part[1]);
    }

    expect($html)->toContain('your Silver &lt;i&gt;plan&lt;/i&gt; subscription at Tom &amp; &quot;Jo&quot; was not approved.</p>')
        ->toContain("<p>Reason: &lt;script&gt;x&lt;/script&gt;<br>\nsee <a href=\"https://a.test/?a=1&amp;b=2\">https://a.test/?a=1&amp;b=2</a></p>");
})->with(['through aFina' => true, 'through sendmail' => false]);

it('sends HTML through sendmail without the Event Log entry when aFina has no transport', function () {
    afsubTransportBoot($this, afina: false);
    afsubCancelMail();
    AfsubTestCore::$mailResult = false;
    afsubDeliverMails();
    $refused = DB::table('afsub_mails')->first();
    AfsubTestCore::$mailResult = true;
    afsubAt('2026-12-06 11:00:00');
    afsubDeliverMails();

    expect($refused)->toMatchObject(['status' => 'pending', 'error' => 'sendmail_failed'])
        ->and(DB::table('afsub_mails')->value('status'))->toBe('sent')
        ->and(AfsubTestCore::$mails)->toHaveCount(2)
        ->and(AfsubTestCore::$mails[1])->toMatchArray(['to' => 'member42@example.test', 'logged' => false])
        ->and(AfsubTestCore::$mails[1])->not->toHaveKey('type')
        ->and(AfsubTestCore::$mails[1]['body'])->toStartWith("<p>Hello,</p>\n<p>your Silver, monthly subscription")
        ->and(EvoMailLogGuard::logging())->toBeTrue();
});

it('sends once when a second tick runs beside the first', function () {
    afsubCancelMail();
    $second = null;
    afsubAfterSql(AFSUB_CLAIM, static function () use (&$second): void {
        $second = afsubDeliverMails();
    });

    expect(afsubDeliverMails())->toBe(1)
        ->and($second)->toBe(0)
        ->and(afsubMailLog())->toHaveCount(1);
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('sends the consent once when the outbox and a tick meet', function (bool $tickFirst) {
    $uuid = afsubActive();
    $mails = $this->app->make(Mails::class);
    $id = (int) afsubRow($uuid)->id;
    $outbox = fn () => $mails->consentRecorded($this->app->make(Consents::class)->confirmation($id));
    $other = null;
    $tickFirst && $mails->queue($id, Mails::CONSENT, 'consent');
    afsubAfterSql(AFSUB_CLAIM, static function () use (&$other, $tickFirst, $outbox): void {
        try {
            $other = $tickFirst ? $outbox() : afsubDeliverMails();
        } catch (MailNotSent $e) {
            $other = $e->reason;
        }
    });
    $tickFirst ? afsubDeliverMails() : $outbox();
    $outbox();

    // The outbox that found the mail claimed stays pending and asks again.
    expect($other)->toBe($tickFirst ? 'pending' : 0)
        ->and(afsubMailLog())->toHaveCount(1)
        ->and(DB::table('afsub_mails')->where('kind', 'consent')->pluck('status')->all())->toBe(['sent']);
})->with(['the tick claimed it' => true, 'the outbox claimed it' => false])->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('sends and records nothing for a claimed mail whose subscription is erased before it goes out', function () {
    afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.deleted', afsubState((string) DB::table('afsub_subscriptions')->value('uuid'), ['status' => 'canceled',
        'canceled_at' => AFSUB_PERIOD_END, 'occurred_at' => '2027-01-06T09:59:30.000Z']));
    afsubDeliver();
    $this->app->make(Mails::class)->queue((int) DB::table('afsub_subscriptions')->value('id'), Mails::CONSENT, 'consent');
    afsubAfterSql(AFSUB_CLAIM, static fn () => afsubEraseMember());

    expect(afsubDeliverMails())->toBe(0)
        ->and(DB::table('afsub_subscriptions')->value('erased_at'))->not->toBeNull()
        ->and(DB::table('afsub_mails')->count())->toBe(0)
        ->and($this->cms->smtp->received)->toBe([])
        ->and(afsubMailLog())->toBe([]);
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('removes the address of an erased member from the records of aFina, named by the user id only', function () {
    afsubCancelMail();
    afsubDeliverMails();
    $before = afsubMailLog()[0]->address_hash;
    afsubEraseMember();

    expect($before)->not->toBeNull()
        ->and(afsubMailLog()[0])->toMatchObject(['address_hash' => null, 'address_masked' => null, 'outcome' => 'sent']);
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('removes the address a mail left that went out while the erasure ran', function () {
    $uuid = afsubActive();
    afsubSubscriptions()->cancel($uuid, true, 'u');
    afsubDeliver();
    // Between the first look for the address and the transaction of the erasure, which waits for such a mail.
    afsubAfterSql('from "afina_package_mails" where "address_hash"', static fn () => afsubDeliverMails());
    afsubEraseMember();

    expect(afsubMailLog())->toHaveCount(1)
        ->and(afsubMailLog()[0])->toMatchObject(['outcome' => 'sent', 'address_hash' => null, 'address_masked' => null]);
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('erases nothing when aFina cannot look for the address, so the erasure can be repeated', function () {
    $uuid = afsubCancelMail();
    afsubDeliverMails();
    putenv('AFINA_ERASURE_PEPPER=broken');
    // As in a new process: the key is read once.
    $this->app->instance(PackageMails::class, new PackageMails(new SiteHtmlMail(fn () => $this->cms), new NullLogger()));

    expect(static fn () => afsubEraseMember())->toThrow(ErasurePepperException::class)
        ->and(afsubRow($uuid)->erasure_requested_at)->toBeNull();
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('finishes the records of mails when an erasure is repeated that failed at its end', function () {
    afsubCancelMail();
    afsubDeliverMails();
    $row = (array) afsubMailLog()[0];
    // As after the transaction of the erasure: the user is unlinked, and a mail that went out meanwhile left its record.
    DB::table('afsub_subscriptions')->update(['local_user_id' => '0', 'erased_at' => '2026-12-10 10:00:00']);
    DB::table('afsub_members')->delete();
    DB::table('afsub_checkouts')->delete();
    Container::getInstance()['config']->set(SharedSubject::SETTING, true);
    foreach ([['actor' => 'admin:1'], ['reason' => 'request', 'actor' => ' ']] as $incomplete) {
        Container::getInstance()['events']->dispatch(SubjectListener::EVENT, [['action' => 'erase', 'subject' => SharedSubject::subject(null, '42', []), 'dry_run' => false] + $incomplete]);
    }
    expect(afsubMailLog()[0]->address_hash)->not->toBeNull();
    expect($row['address_hash'])->not->toBeNull()->and(Container::getInstance()->make(Elcreator\aFinaSubscriptions\Privacy\SubjectData::class)->find('42'))->toBe([]);

    afsubEraseMember();

    expect(afsubMailLog()[0])->toMatchObject(['address_masked' => null, 'address_hash' => null]);
})->skip($noPackageMails, AFSUB_OLD_KERNEL);

it('has a label for every kind, and tells the operator\'s apart', function () {
    $lang = require afsubPath('lang/en/global.php');
    $kinds = array_filter((new ReflectionClass(Mails::class))->getConstants(), static fn ($v, $k) => is_string($v) && isset($lang['ui_mail_' . $v]), ARRAY_FILTER_USE_BOTH);

    expect($kinds)->toHaveCount(7);

    foreach ($kinds as $kind) {
        expect($lang['mail_kind_' . $kind] ?? '')->not->toBe('')
            ->and(str_contains($lang['mail_kind_' . $kind], 'operator'))->toBe(in_array($kind, Mails::OPERATOR, true));
    }
});

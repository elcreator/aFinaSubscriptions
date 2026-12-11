<?php

use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Privacy\SubjectData;
use Elcreator\aFinaSubscriptions\Privacy\SubjectListener;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

/** Asks the packages the way aFina's subject commands do, with sharing switched on unless told otherwise. */
function afsubAsk(string $action, ?string $userId = '42', bool $dryRun = true, array $extra = [], bool $shared = true, ?string $email = null): array
{
    Illuminate\Container\Container::getInstance()['config']->set(SharedSubject::SETTING, $shared);

    return (new SharedSubject())->ask($action, SharedSubject::subject($email, $userId, []), $dryRun, $extra);
}

function afsubErase(string $userId = '42'): array
{
    return afsubAsk('erase', $userId, false, ['actor' => 'admin:1', 'reason' => 'Art. 17 request', 'erasure_id' => 'er-1']);
}

/**
 * The package's own answer before aFina normalises it: aFina keeps only package, locations, found, exported and
 * erased of a package answer for now, so needs_review is read here.
 */
function afsubListen(string $action, bool $dryRun = true): array
{
    $app = Illuminate\Container\Container::getInstance();
    $app['config']->set(SharedSubject::SETTING, true);
    $answers = array_values(array_filter($app['events']->dispatch(SubjectListener::EVENT, [['action' => $action,
        'subject' => SharedSubject::subject(null, '42', []), 'dry_run' => $dryRun, 'actor' => 'admin:1', 'reason' => 'Art. 17 request', 'erasure_id' => 'er-1']])));

    return $answers[0] ?? [];
}

/** An active subscription of user 42 that the provider canceled and that ended after its period. */
function afsubEnded(): string
{
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.deleted', afsubState($uuid, ['status' => 'canceled', 'canceled_at' => AFSUB_PERIOD_END,
        'occurred_at' => '2027-01-06T09:59:30.000Z']));
    afsubDeliver();

    return $uuid;
}

it('finds the subject by user id only, without exporting or erasing while sharing is off', function () {
    $uuid = afsubActive();

    $find = afsubAsk('find', shared: false);

    expect($find)->toHaveCount(1)
        ->and($find[0]['package'])->toBe('aFinaSubscriptions')
        ->and($find[0]['locations'])->toContain('afsub_subscriptions', 'afsub_members', 'afsub_periods', 'afsub_consents')
        ->and($find[0]['found'])->toBeGreaterThan(3)
        ->and(afsubAsk('find', '43'))->toBe([])
        ->and(afsubAsk('find', null, email: 'jana@example.com'))->toBe([])
        ->and(afsubAsk('export', dryRun: false, shared: false))->toBe([])
        ->and(afsubAsk('erase', dryRun: false, extra: ['actor' => 'a', 'reason' => 'r'], shared: false))->toBe([])
        ->and(afsubRow($uuid)->local_user_id)->toBe('42');
});

it('exports the subscriptions with their periods, consent and member row, and nothing of another user', function () {
    $uuid = afsubActive();
    afsubCheckout('silver-monthly', 43, 'form-2');

    $answer = afsubAsk('export', dryRun: false)[0];
    $exported = $answer['exported'];

    expect(array_column($exported['afsub_subscriptions'], 'uuid'))->toBe([$uuid])
        ->and(array_column($exported['afsub_periods'], 'invoice_ref'))->toBe(['in_1'])
        ->and($exported['afsub_consents'])->toHaveCount(1)
        ->and(array_column($exported['afsub_members'], 'local_user_id'))->toBe(['42'])
        ->and(json_encode($exported))->not->toContain('"43"')
        ->and(afsubAsk('export')[0])->not->toHaveKey('exported');
});

it('erases an ended subscription: the user is unlinked, the payment records stay, a second run finds nothing', function () {
    $other = afsubCheckout('silver-monthly', 43, 'form-2');
    $uuid = afsubEnded();
    $id = (int) afsubRow($uuid)->id;
    DB::table('afsub_history')->insert(['subscription_id' => $id, 'at' => '2026-12-07T10:00:00.000Z', 'kind' => 'withdrawal', 'actor_id' => 'member:42']);
    DB::table('afsub_history')->insert(['subscription_id' => $id, 'at' => '2026-12-07T10:00:01.000Z', 'kind' => 'revoked', 'actor_id' => 'manager:7']);
    DB::table('afsub_mails')->insert(['subscription_id' => $id, 'kind' => 'cancel', 'ref' => 'x', 'status' => 'pending', 'data' => '{"plan":"Silver"}']);

    $dry = afsubAsk('erase')[0];
    $answer = afsubErase()[0];
    $row = afsubRow($uuid);

    expect($dry)->not->toHaveKey('erased')
        ->and($dry)->not->toHaveKey('needs_review')
        ->and($answer['erased'])->toBeGreaterThan(0)
        ->and($row)->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'intent_key' => null, 'erasure_id' => 'er-1', 'status' => 'ended'])
        ->and($row->erased_at)->not->toBeNull()
        ->and(afsubMember())->toBeNull()
        ->and(DB::table('afsub_checkouts')->where('local_user_id', '42')->count())->toBe(0)
        ->and(DB::table('afsub_periods')->where('subscription_id', $id)->count())->toBe(1)
        ->and(DB::table('afsub_consents')->where('subscription_id', $id)->value('local_user_id'))->toBe(SubjectData::ERASED_USER)
        ->and(DB::table('afsub_history')->where('subscription_id', $id)->whereNotNull('actor_id')->orderBy('id')->pluck('actor_id')->all())
        ->toBe([SubjectData::ERASED_ACTOR, 'manager:7'])
        ->and(DB::table('afsub_mails')->where('subscription_id', $id)->where('status', 'pending')->count())->toBe(0)
        ->and(afsubRow($other)->local_user_id)->toBe('43')
        ->and(afsubAsk('find'))->toBe([]);
});

/** An ended subscription of user 42 with a refund and a credit decision that carry a staff free-text reason. */
function afsubWithReasons(): array
{
    $uuid = afsubEnded();
    $id = (int) afsubRow($uuid)->id;
    DB::table('afsub_refunds')->insert(['uuid' => 'r-1', 'subscription_id' => $id, 'period_id' => 9001, 'kind' => 'end_now', 'payment_id' => 'p', 'amount_minor' => 1,
        'currency' => 'EUR', 'idempotency_key' => 'k', 'reason' => 'Ask Jane Doe', 'actor_id' => 'manager:7', 'status' => 'confirmed']);
    DB::table('afsub_revocations')->insert(['uuid' => 'v-1', 'subscription_id' => $id, 'period_id' => 9001, 'allowance_id' => 'a', 'kind' => 'k', 'refund_id' => 'r',
        'source' => 'manager', 'refunded_minor' => 1, 'proposed' => 1, 'status' => 'decided', 'reason' => 'Jane agreed', 'observed_at' => '2026-12-07T10:00:00.000Z']);

    return [$uuid, $id, (int) DB::table('afsub_refunds')->where('uuid', 'r-1')->value('id'), (int) DB::table('afsub_revocations')->where('subscription_id', $id)->value('id')];
}

it('lists a refund and a credit decision reason for review and leaves their text unchanged when erasing', function () {
    [$uuid, , $refund, $revocation] = afsubWithReasons();
    $expected = [['location' => 'afsub_refunds', 'id' => $refund, 'reason' => SubjectData::STAFF_TEXT],
        ['location' => 'afsub_revocations', 'id' => $revocation, 'reason' => SubjectData::STAFF_TEXT]];

    $dry = afsubListen('erase');
    $marksAfterDry = DB::table('afsub_refunds')->whereNotNull('reason_review_at')->count() + DB::table('afsub_revocations')->whereNotNull('reason_review_at')->count();
    $answer = afsubListen('erase', false);

    expect($dry['needs_review'])->toBe($expected)
        ->and($marksAfterDry)->toBe(0)
        ->and($answer['needs_review'])->toBe($expected)
        ->and(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and(DB::table('afsub_refunds')->where('id', $refund)->value('reason'))->toBe('Ask Jane Doe')
        ->and(DB::table('afsub_revocations')->where('id', $revocation)->value('reason'))->toBe('Jane agreed');
});

it('keeps the free-text reasons marked on their rows after the erasure, for the module read and subscriptions.health', function () {
    [, $id, $refund, $revocation] = afsubWithReasons();
    $other = DB::table('afsub_refunds')->insertGetId(['uuid' => 'r-2', 'subscription_id' => $id + 100, 'period_id' => 9002, 'kind' => 'end_now', 'payment_id' => 'p2',
        'amount_minor' => 1, 'currency' => 'EUR', 'idempotency_key' => 'k2', 'reason' => 'Someone else', 'actor_id' => 'manager:7', 'status' => 'confirmed']);

    afsubErase();
    $marked = DB::table('afsub_refunds')->where('id', $refund)->value('reason_review_at');
    afsubErase();
    $reads = $this->app->make(Elcreator\aFinaSubscriptions\Admin\Reads::class);
    $health = $reads->health()['reason_reviews'];

    expect($marked)->not->toBeNull()
        ->and(DB::table('afsub_refunds')->where('id', $refund)->value('reason_review_at'))->toBe($marked)
        ->and(DB::table('afsub_refunds')->where('id', $other)->value('reason_review_at'))->toBeNull()
        ->and($health['count'])->toBe(2)
        ->and(array_map(static fn (array $i): array => [$i['location'], $i['id'], $i['subscription_id']], $health['items']))
        ->toBe([['afsub_refunds', $refund, $id], ['afsub_revocations', $revocation, $id]])
        ->and(json_encode($health))->not->toContain('Jane')
        ->and(array_column($reads->reasonReviews()['items'], 'reason'))->toBe(['Ask Jane Doe', 'Jane agreed']);
});

it('clears a marked reason and logs it, and refuses a row that is not marked', function () {
    [, $id, $refund, $revocation] = afsubWithReasons();
    afsubErase();
    $reviews = $this->app->make(Elcreator\aFinaSubscriptions\Privacy\ReasonReviews::class);

    $reviews->clear('afsub_refunds', $refund, 'manager:7');
    $reviews->clear('afsub_revocations', $revocation, 'manager:7');

    expect(DB::table('afsub_refunds')->where('id', $refund)->first())->toMatchObject(['reason' => '', 'reason_review_at' => null])
        ->and(DB::table('afsub_revocations')->where('id', $revocation)->first())->toMatchObject(['reason' => null, 'reason_review_at' => null])
        ->and(DB::table('afsub_history')->where('subscription_id', $id)->where('kind', 'reason_cleared')->orderBy('id')->get(['to', 'actor_id'])->map(fn ($r) => (array) $r)->all())
        ->toBe([['to' => 'afsub_refunds:' . $refund, 'actor_id' => 'manager:7'], ['to' => 'afsub_revocations:' . $revocation, 'actor_id' => 'manager:7']])
        ->and($this->app->make(Elcreator\aFinaSubscriptions\Admin\Reads::class)->health()['reason_reviews'])->toBe(['count' => 0, 'page' => 1, 'pages' => 1, 'items' => []])
        ->and(afsubRefusal(fn () => $reviews->clear('afsub_refunds', $refund, 'manager:7')))->toBe('reason_not_marked')
        ->and(afsubRefusal(fn () => $reviews->clear('afsub_history', 1, 'manager:7')))->toBe('reason_not_marked');
});

it('leaves a subscription that still bills for review and marks it, keeping the member level', function () {
    $uuid = afsubActive();

    $dry = afsubListen('erase');
    $kernel = afsubErase()[0];
    $answer = afsubListen('erase', false);
    $row = afsubRow($uuid);

    expect($dry['needs_review'])->toBe([['location' => 'afsub_subscriptions', 'id' => (int) $row->id, 'reason' => SubjectData::NOT_ENDED]])
        ->and($kernel['erased'])->toBe(0)
        ->and($kernel['found'])->toBeGreaterThan(0)
        ->and($answer['erased'])->toBe(0)
        ->and($answer['needs_review'][0]['reason'])->toBe(SubjectData::NOT_ENDED)
        ->and($row)->toMatchObject(['local_user_id' => '42', 'status' => 'active', 'erased_at' => null])
        ->and($row->erasure_requested_at)->not->toBeNull()
        ->and(afsubMember()->level)->toBe('silver')
        ->and($this->app->make(Elcreator\aFinaSubscriptions\Admin\Reads::class)->health()['erasure_requests'][0]['id'])->toBe($uuid);
});

it('reviews a subscription ended here while the provider may still bill it', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-07 09:59:00');
    $this->app->make(Elcreator\aFinaSubscriptions\Ticker::class)->run();

    $answer = afsubListen('erase', false);

    expect(afsubRow($uuid))->toMatchObject(['status' => 'ended', 'provider_status' => 'active', 'local_user_id' => '42'])
        ->and($answer['needs_review'][0]['reason'])->toBe(SubjectData::PROVIDER_BILLING);
});

it('reviews an ended subscription with a refund in flight', function () {
    $uuid = afsubEnded();
    $row = afsubRow($uuid);
    DB::table('afsub_refunds')->insert(['uuid' => 'r-1', 'subscription_id' => $row->id, 'period_id' => DB::table('afsub_periods')->value('id'),
        'kind' => 'end_now', 'payment_id' => 'pi_in_1', 'amount_minor' => 690, 'currency' => 'EUR', 'idempotency_key' => 'k', 'reason' => 'r',
        'actor_id' => 'manager:1', 'status' => 'pending']);

    expect(afsubListen('erase', false)['needs_review'][0]['reason'])->toBe(SubjectData::REFUND_OPEN)
        ->and(afsubRow($uuid)->local_user_id)->toBe('42');
});

it('expires an open checkout at the provider and erases it, asked the way aFina\'s erase command asks', function () {
    $uuid = afsubCheckout();
    $ref = afsubRow($uuid)->checkout_ref;

    afsubErase();

    expect($ref)->toStartWith('mock_cs_')
        ->and(afsubMock()->expiredCheckouts)->toBe([$ref])
        ->and(afsubRow($uuid)->local_user_id)->toBe(SubjectData::ERASED_USER)
        ->and(DB::table('afsub_checkouts')->count())->toBe(0);
});

it('reviews an open checkout the provider does not expire until the checkout expired', function () {
    $uuid = afsubCheckout();
    afsubMock()->completedCheckouts[] = afsubRow($uuid)->checkout_ref;

    $open = afsubListen('erase', false);
    afsubAt('2026-12-10 10:00:00');
    $later = afsubListen('erase', false);

    expect($open['needs_review'][0]['reason'])->toBe(SubjectData::OPEN_CHECKOUT)
        ->and($later)->not->toHaveKey('needs_review')
        ->and(afsubRow($uuid)->local_user_id)->toBe(SubjectData::ERASED_USER);
});

it('expires no checkout on a dry run', function () {
    afsubCheckout();

    $review = afsubListen('erase');

    expect($review['needs_review'][0]['reason'] ?? null)->toBe(SubjectData::OPEN_CHECKOUT)
        ->and(afsubMock()->expiredCheckouts)->toBe([]);
});

it('never links an erased subscription again when its events are replayed', function () {
    $uuid = afsubEnded();
    afsubErase();
    $applier = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class);
    $changed = afsubEvents(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::CHANGED);
    $paid = afsubEvents(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::INVOICE_PAID);

    $receipts = [$applier->changed($changed[0]), $applier->invoicePaid($paid[0])];
    $settled = $applier->settleWaiting((string) afsubRow($uuid)->connection_id, 'sub_1');

    expect($receipts[0])->toBe(['skipped' => 'erased'])
        ->and($settled)->toBe(0)
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'status' => 'ended'])
        ->and(DB::table('afsub_members')->count())->toBe(0);
});

it('skips a refund made elsewhere after the erasure and refuses refund commands on an erased subscription', function () {
    $uuid = afsubEnded();
    afsubErase();
    $events = count(afsubEvents());

    afsubDashboardRefund('in_1', 300, 're_dash_9');
    afsubDeliver();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    $refunds = $this->app->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class);

    expect(afsubRefusal(fn () => $refunds->endNow($uuid, 'Charged by mistake')))->toBe('erased')
        ->and(afsubRefusal(fn () => $refunds->withdraw($uuid, '2027-01-06T09:00:00.000Z', 'Withdrew')))->toBe('erased')
        ->and(DB::table('afsub_revocations')->count())->toBe(0)
        ->and(DB::table('afsub_mails')->where('status', 'pending')->count())->toBe(0)
        ->and(DB::table('afsub_members')->count())->toBe(0)
        ->and(collect(afsubEvents())->slice($events)->filter(fn ($e) => ($e->payload['local_user_id'] ?? null) !== null)->all())->toBe([]);
});

/** Erases user 42 once, right after the next read of a subscription row by $column and before anything locks it. */
function afsubEraseAfterRead(string $column): void
{
    $armed = true;
    DB::connection()->listen(static function ($query) use (&$armed, $column) {
        if ($armed && str_starts_with($query->sql, 'select * from "afsub_subscriptions" where') && str_contains($query->sql, '"' . $column . '" = ?')) {
            $armed = false;
            afsubErase();
        }
    });
}

/** An ended subscription with a later provider state and a later paid invoice waiting to be applied. */
function afsubLateEvents(): array
{
    $uuid = afsubEnded();
    afsubAt('2027-01-06 11:00:00');
    afsubWebhook('evt_sub_3', 'subscription.updated', afsubState($uuid, ['status' => 'canceled', 'canceled_at' => AFSUB_PERIOD_END, 'price' => 'price_gold_m',
        'occurred_at' => '2027-01-06T10:30:00.000Z']));
    afsubWebhook('evt_in_2', 'invoice.paid', afsubInvoice('in_2', $uuid, ['occurred_at' => '2027-01-06T10:31:00.000Z']));
    afsubWebhook('evt_fail_3', 'invoice.payment_failed', ['payment_id' => 'pi_in_3', 'invoice_id' => 'in_3', 'subscription_id' => 'sub_1', 'attempt' => 1,
        'billing_reason' => 'cycle', 'failure_code' => 'card_declined', 'occurred_at' => '2027-01-06T10:32:00.000Z']);
    $changed = afsubEvents(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::CHANGED);
    $paid = afsubEvents(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::INVOICE_PAID);
    $failed = afsubEvents(Elcreator\aFina\Events\Subscriptions\SubscriptionContract::INVOICE_FAILED);

    return [$uuid, end($changed), end($paid), end($failed)];
}

it('skips a provider state for a subscription erased between its read and its lock', function () {
    [$uuid, $changed] = afsubLateEvents();
    $before = afsubRow($uuid);
    expect($changed->payload['revision'])->toBeGreaterThan((int) $before->kernel_revision);
    afsubEraseAfterRead('subscription_ref');

    $receipt = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class)->changed($changed);

    expect($receipt)->toBe(['skipped' => 'erased'])
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'status' => 'ended',
            'kernel_revision' => $before->kernel_revision, 'observed_at' => $before->observed_at])
        ->and(DB::table('afsub_members')->count())->toBe(0);
});

it('records a paid invoice unlinked when its subscription is erased between the read and the lock', function () {
    [$uuid, , $paid] = afsubLateEvents();
    afsubEraseAfterRead('subscription_ref');

    $receipt = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class)->invoicePaid($paid);

    expect($receipt)->toMatchArray(['period' => 'unlinked'])
        ->and(afsubPeriod('in_2')->status)->toBe('unlinked')
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'status' => 'ended'])
        ->and(DB::table('afsub_members')->count())->toBe(0);
});

it('leaves no member state behind for a subscription erased between its read and its lock', function (string $column, Closure $apply, mixed $skipped) {
    [$uuid, , , $failed] = afsubLateEvents();
    $applier = $this->app->make(Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class);
    afsubEraseAfterRead($column);

    expect($apply($applier, afsubRow($uuid), $failed))->toBe($skipped)
        ->and(afsubRow($uuid)->local_user_id)->toBe(SubjectData::ERASED_USER)
        ->and(DB::table('afsub_members')->count())->toBe(0);
})->with([
    'payment failure' => ['subscription_ref', fn ($applier, $row, $failed) => $applier->invoiceFailed($failed), ['skipped' => 'erased']],
    'deadline' => ['id', fn ($applier, $row) => $applier->expire((int) $row->id), null],
    'waiting periods' => ['subscription_ref', fn ($applier, $row) => $applier->settleWaiting((string) $row->connection_id, 'sub_1'), 0],
]);

it('refuses a refund whose subscription is erased after the check, before the refund is asked', function () {
    $uuid = afsubEnded();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    $refunds = $this->app->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class);
    afsubEraseAfterRead('uuid');

    expect(afsubRefusal(fn () => $refunds->endNow($uuid, 'Charged by mistake')))->toBe('erased')
        ->and(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and(DB::table('afsub_refunds')->count())->toBe(0)
        ->and(afsubMock()->refunds)->toBe([])
        ->and(DB::table('afsub_members')->count())->toBe(0);
});

it('refuses an erasure without an actor and a reason, and changes nothing', function () {
    $uuid = afsubEnded();

    $answer = afsubAsk('erase', dryRun: false, extra: ['erasure_id' => 'er-1'])[0];

    expect($answer['error'])->toBe('listener_failed')
        ->and(afsubRow($uuid)->local_user_id)->toBe('42');
});

it('answers for its data while the package is switched off', function () {
    $this->app = afsubBoot(['enabled' => false]);
    (new aFinaSubscriptionsServiceProvider($this->app))->boot();
    DB::table('afsub_subscriptions')->insert(['uuid' => '00000000-0000-4000-8000-000000000001', 'environment' => 'live', 'local_user_id' => '42',
        'connection_id' => 'c', 'subscription_ref' => 'sub_9', 'status' => 'ended', 'provider_status' => 'canceled']);

    expect($this->app['events']->hasListeners(SubjectListener::EVENT))->toBeTrue()
        ->and(afsubAsk('find')[0]['found'])->toBe(1)
        ->and(afsubErase()[0]['erased'])->toBe(1)
        ->and(DB::table('afsub_subscriptions')->value('local_user_id'))->toBe(SubjectData::ERASED_USER);
});

/** Erases user 42 once, right after the next query whose SQL contains $needle has run. */
function afsubEraseAfterSql(string $needle): void
{
    $armed = true;
    DB::connection()->listen(static function ($query) use (&$armed, $needle) {
        if ($armed && str_contains($query->sql, $needle)) {
            $armed = false;
            afsubErase();
        }
    });
}

/** A refund request decision of the kernel about the ended subscription's paid period, delivered straight to the package. */
function afsubDecision(array $payload): Elcreator\aFina\Events\IntegrationEvent
{
    return Elcreator\aFina\Events\IntegrationEvent::fromArray(['event_type' => 'RefundRequestDecided', 'payload' => $payload + ['request_id' => 'rq-1',
        'payment_id' => (string) afsubPeriod('in_1')->payment_id, 'amount_minor' => 690, 'currency' => 'EUR', 'source' => 'afinasubscriptions',
        'decided_by' => 'manager:1']] + afsubEvents()[0]->toArray());
}

it('takes back no credits and mails nothing for a refund event whose subscription is erased after the check', function () {
    $uuid = afsubEnded();
    $events = count(afsubEvents());
    afsubEraseAfterSql('select exists(select * from "afsub_subscriptions"');

    afsubDashboardRefund('in_1', 300, 're_dash_9');
    afsubDeliver();

    expect(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and(DB::table('afsub_revocations')->count())->toBe(0)
        ->and(DB::table('afsub_mails')->where('status', 'pending')->count())->toBe(0)
        ->and(collect(afsubEvents())->slice($events)->filter(fn ($e) => ($e->payload['local_user_id'] ?? null) !== null)->all())->toBe([]);
});

it('ends no access and records no refund for an approved withdrawal whose subscription is erased before the lock', function () {
    $uuid = afsubEnded();
    afsubEraseAfterRead('id');

    $receipt = $this->app->make(Elcreator\aFinaSubscriptions\Refunds\RefundEvents::class)->decided(afsubDecision(['decision' => 'approved',
        'reason_code' => 'withdrawal', 'refund_status' => 'confirmed', 'refund_id' => 're_rq_1']));

    expect($receipt)->toBe(['skipped' => 'erased'])
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'revoked_at' => null])
        ->and(DB::table('afsub_refunds')->count())->toBe(0)
        ->and(DB::table('afsub_members')->count())->toBe(0)
        ->and(DB::table('afsub_mails')->where('status', 'pending')->count())->toBe(0);
});

it('queues no decision mail for a subscription erased after the check', function () {
    $uuid = afsubEnded();
    afsubEraseAfterSql('select exists(select * from "afsub_subscriptions"');

    $receipt = $this->app->make(Elcreator\aFinaSubscriptions\Refunds\RefundEvents::class)->decided(afsubDecision(['decision' => 'rejected',
        'reason_code' => 'other', 'reason' => 'Outside the window']));

    expect($receipt)->toBe(['mail' => false])
        ->and(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and(DB::table('afsub_mails')->count())->toBe(0);
});

it('queues no operator alert again for a failed refund of an erased subscription', function () {
    $uuid = afsubEnded();
    $row = afsubRow($uuid);
    DB::table('afsub_refunds')->insert(['uuid' => 'r-1', 'subscription_id' => $row->id, 'period_id' => DB::table('afsub_periods')->value('id'),
        'kind' => 'end_now', 'payment_id' => 'pi_in_1', 'amount_minor' => 690, 'currency' => 'EUR', 'idempotency_key' => 'k', 'reason' => 'r',
        'actor_id' => 'manager:1', 'status' => 'failed', 'ended_access_at' => '2027-01-06T09:00:00.000Z']);
    $mails = $this->app->make(Elcreator\aFinaSubscriptions\Mail\Mails::class);
    expect($mails->alertOperator())->toBe(1);

    afsubErase();

    expect(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and($mails->alertOperator())->toBe(0)
        ->and(DB::table('afsub_mails')->where('status', 'pending')->count())->toBe(0);
});

it('ends no access for a refund whose subscription is erased once the refund is confirmed, before access ends', function () {
    $uuid = afsubEnded();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    $refunds = $this->app->make(Elcreator\aFinaSubscriptions\Refunds\Refunds::class);
    $armed = true;
    DB::connection()->listen(static function ($query) use (&$armed) {
        if ($armed && str_starts_with($query->sql, 'update "afsub_refunds"') && DB::table('afsub_refunds')->value('status') === 'confirmed') {
            $armed = false;
            afsubErase();
        }
    });

    expect(afsubRefusal(fn () => $refunds->endNow($uuid, 'Charged by mistake')))->toBe('erased')
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'revoked_at' => null])
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(DB::table('afsub_history')->where('kind', 'revoked')->count())->toBe(0)
        ->and(DB::table('afsub_members')->count())->toBe(0);
});

/** Runs $during once, while the provider checkout call is in flight: right after aFina records its operation. */
function afsubDuringCheckoutCall(Closure $during): void
{
    $armed = true;
    DB::connection()->listen(static function ($query) use (&$armed, $during) {
        if ($armed && str_starts_with($query->sql, 'insert into "afina_operations"')) {
            $armed = false;
            $during();
        }
    });
}

it('reviews a checkout whose provider call is still in flight after the checkout expired, and keeps it open once the call answers', function () {
    $this->app = afsubBoot(['checkout' => ['ttl_minutes' => 5]]);
    $erasure = null;
    afsubDuringCheckoutCall(static function () use (&$erasure) {
        afsubAt(Carbon\Carbon::now()->addMinutes(10)->toDateTimeString());
        $erasure = afsubListen('erase', false);
    });

    $uuid = afsubCheckout();
    $row = afsubRow($uuid);

    expect($erasure['needs_review'][0]['reason'] ?? null)->toBe(SubjectData::OPEN_CHECKOUT)
        ->and($row->local_user_id)->toBe('42')
        ->and($row->erasure_requested_at)->not->toBeNull()
        ->and(DB::table('afsub_checkout_calls')->count())->toBe(0)
        ->and(DB::table('afsub_checkouts')->where('subscription_id', $row->id)->value('expires_at'))
            ->toBe(Carbon\Carbon::now()->addDay()->format('Y-m-d\TH:i:s.v\Z'));
});

it('reviews a checkout whose provider call never answered however late, without a timeout', function () {
    $this->app = afsubBoot(['checkout' => ['ttl_minutes' => 5]]);
    afsubDuringCheckoutCall(static fn () => throw new RuntimeException('Connection reset.'));
    afsubCaught(fn () => afsubCheckout());
    $row = DB::table('afsub_subscriptions')->first();

    afsubAt('2027-03-01 10:00:00');
    $erasure = afsubListen('erase', false);

    expect($erasure['needs_review'][0]['reason'] ?? null)->toBe(SubjectData::OPEN_CHECKOUT)
        ->and(afsubRow((string) $row->uuid)->local_user_id)->toBe('42')
        ->and(DB::table('afsub_checkout_calls')->where('subscription_id', $row->id)->count())->toBe(1);
});

/**
 * Answers the package's provider checkout calls with $answers in turn (each a closure), in place of aFina's
 * RecurringPayments; $expire answers expireCheckout(), and without it the provider cannot expire a checkout.
 */
function afsubScriptedProvider(array $answers, ?Closure $expire = null): object
{
    $provider = new class ($answers, $expire) {
        /** @var list<string> */
        public array $expired = [];

        public function __construct(public array $answers, public ?Closure $expire)
        {
        }

        public function checkout(mixed ...$arguments): Elcreator\aFina\Finance\Data\SubscriptionCheckout
        {
            return (array_shift($this->answers))();
        }

        public function canExpireCheckout(mixed $context): bool
        {
            return $this->expire !== null;
        }

        public function expireCheckout(mixed $context, string $checkoutRef, string $idempotencyKey): Elcreator\aFina\Finance\Data\SubscriptionCheckout
        {
            $this->expired[] = $checkoutRef;

            return ($this->expire)($checkoutRef);
        }
    };
    Illuminate\Container\Container::getInstance()->instance(Elcreator\aFina\Finance\Subscriptions\RecurringPayments::class, $provider);

    return $provider;
}

function afsubSession(string $ref, ?string $expiresIn = '+1 hour'): Elcreator\aFina\Finance\Data\SubscriptionCheckout
{
    return new Elcreator\aFina\Finance\Data\SubscriptionCheckout(Elcreator\aFina\Finance\Data\OutcomeStatus::PENDING, $ref, 'https://pay.example.test/' . $ref,
        expiresAt: $expiresIn === null ? null : Carbon\Carbon::now()->modify($expiresIn)->toDateTimeImmutable());
}

it('keeps the call whose answer was lost although another call of the same checkout answered meanwhile', function () {
    afsubScriptedProvider([
        static function () {
            afsubAt('2026-12-06 10:01:00');
            afsubCheckout();

            throw new RuntimeException('Connection reset.');
        },
        static fn () => afsubSession('cs_1'),
    ]);

    afsubCaught(fn () => afsubCheckout());
    afsubAt('2026-12-08 10:00:00');
    $erasure = afsubListen('erase', false);

    expect($erasure['needs_review'][0]['reason'] ?? null)->toBe(SubjectData::OPEN_CHECKOUT)
        ->and(DB::table('afsub_subscriptions')->count())->toBe(1)
        ->and(DB::table('afsub_checkout_calls')->count())->toBe(1);
});

it('lets a later answer with an expiry settle a call that answered without one, but never a call still waiting', function () {
    afsubScriptedProvider([
        static function () {
            afsubCheckout();

            return afsubSession('cs_1');
        },
        static fn () => new Elcreator\aFina\Finance\Data\SubscriptionCheckout(Elcreator\aFina\Finance\Data\OutcomeStatus::UNKNOWN),
    ]);
    $calls = [];
    DB::connection()->listen(static function ($query) use (&$calls) {
        if (str_starts_with($query->sql, 'update "afsub_checkout_calls"')) {
            $calls[] = DB::table('afsub_checkout_calls')->orderBy('id')->pluck('answered_at')->all();
        }
    });

    afsubCheckout();

    expect($calls)->toBe([[null, '2026-12-06T10:00:00.000Z']])
        ->and(DB::table('afsub_checkout_calls')->count())->toBe(0);
});

it('reviews a checkout answered without an expiry until the provider expires its session', function () {
    $provider = afsubScriptedProvider([static fn () => afsubSession('cs_1', null)],
        static fn (string $ref) => new Elcreator\aFina\Finance\Data\SubscriptionCheckout(Elcreator\aFina\Finance\Data\OutcomeStatus::REJECTED, $ref, errorCode: 'checkout_completed'));
    $uuid = afsubCheckout();
    afsubAt('2026-12-20 10:00:00');

    $refused = afsubListen('erase', false);
    $provider->expire = static fn (string $ref) => new Elcreator\aFina\Finance\Data\SubscriptionCheckout(Elcreator\aFina\Finance\Data\OutcomeStatus::CONFIRMED, $ref);
    $expired = afsubListen('erase', false);

    expect($refused['needs_review'][0]['reason'] ?? null)->toBe(SubjectData::OPEN_CHECKOUT)
        ->and($expired)->not->toHaveKey('needs_review')
        ->and($provider->expired)->toBe(['cs_1', 'cs_1'])
        ->and(afsubRow($uuid))->toMatchObject(['local_user_id' => SubjectData::ERASED_USER, 'checkout_ref' => 'cs_1'])
        ->and(DB::table('afsub_checkout_calls')->count())->toBe(0);
});

it('sends no claimed mail once its subscription is erased before it goes out', function () {
    $this->app = afsubBoot(['mails' => ['enabled' => true, 'operator_email' => 'ops@example.test']]);
    $mailer = new class implements Elcreator\aFinaSubscriptions\Mail\Mailer {
        public array $sent = [];

        public function send(string $to, string $subject, string $body): void
        {
            $this->sent[] = $to;
        }
    };
    $this->app->instance(Elcreator\aFinaSubscriptions\Mail\Mailer::class, $mailer);
    $uuid = afsubEnded();
    $row = afsubRow($uuid);
    DB::table('afsub_refunds')->insert(['uuid' => 'r-1', 'subscription_id' => $row->id, 'period_id' => DB::table('afsub_periods')->value('id'),
        'kind' => 'end_now', 'payment_id' => 'pi_in_1', 'amount_minor' => 690, 'currency' => 'EUR', 'idempotency_key' => 'k', 'reason' => 'r',
        'actor_id' => 'manager:1', 'status' => 'failed', 'ended_access_at' => '2027-01-06T09:00:00.000Z']);
    $mails = $this->app->make(Elcreator\aFinaSubscriptions\Mail\Mails::class);
    expect($mails->alertOperator())->toBe(1);
    afsubEraseAfterSql('update "afsub_mails" set "attempts"');

    $sent = $mails->deliver();

    expect($sent)->toBe(0)
        ->and($mailer->sent)->toBe([])
        ->and(afsubRow($uuid)->erased_at)->not->toBeNull()
        ->and(DB::table('afsub_mails')->where('status', 'sent')->count())->toBe(0);
});

it('filters the reason reviews by environment and pages them', function () {
    [, $id] = afsubWithReasons();
    DB::table('afsub_refunds')->where('subscription_id', $id)->update(['reason_review_at' => '2026-12-01T10:00:00.000Z']);
    DB::table('afsub_revocations')->where('subscription_id', $id)->update(['reason_review_at' => '2026-12-02T10:00:00.000Z']);
    $env = (string) DB::table('afsub_subscriptions')->where('id', $id)->value('environment');
    $otherEnv = $env === 'live' ? 'test' : 'live';
    $reads = $this->app->make(Elcreator\aFinaSubscriptions\Admin\Reads::class);
    $size = Elcreator\aFinaSubscriptions\Admin\Reads::PAGE_SIZE;
    foreach (range(1, $size) as $n) {
        DB::table('afsub_refunds')->insert(['uuid' => "rp-$n", 'subscription_id' => $id, 'period_id' => 9100 + $n, 'kind' => 'end_now', 'payment_id' => "pp$n", 'amount_minor' => 1,
            'currency' => 'EUR', 'idempotency_key' => "kp$n", 'reason' => 'x', 'actor_id' => 'manager:7', 'status' => 'confirmed', 'reason_review_at' => '2026-12-03T10:00:00.000Z']);
    }

    $second = $reads->health(7, $env, 2)['reason_reviews'];

    expect($reads->health(7, $otherEnv)['reason_reviews'])->toBe(['count' => 0, 'page' => 1, 'pages' => 1, 'items' => []])
        ->and($reads->health(7, $env)['reason_reviews']['count'])->toBe($size + 2)
        ->and($second)->toMatchArray(['count' => $size + 2, 'page' => 2, 'pages' => 2])
        ->and(count($second['items']))->toBe(2)
        ->and($reads->reasonReviews(true, null, 99)['page'])->toBe(2);
});

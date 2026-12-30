<?php

use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Mcp\Tools\HealthTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\MemberTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\RefundTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\RevokeTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\RetryTool;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use EvolutionCMS\eMCP\Support\CallPermissions;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;

require_once dirname(__DIR__) . '/Support/McpStubs.php';

beforeEach(function () {
    $this->app = afsubBoot();
    $this->app->instance(Recipients::class, new class implements Recipients {
        public function email(string $environment, string $userId): ?string
        {
            return 'jane.doe@example.test';
        }
    });
    CallPermissions::$destructive = false;
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view'];
});

/** @return array{0: bool, 1: array<string, mixed>} whether the result is an error, and its JSON object */
function afsubCall(string $tool, array $args = []): array
{
    $result = (new $tool())->handle(new Request($args));
    $response = $result instanceof Laravel\Mcp\ResponseFactory ? $result->responses()[0] : $result;

    return [$response->isError(), json_decode($response->text, true)];
}

it('registers its five tools with eMCP under subscriptions.*', function () {
    $this->app->instance(ToolRegistry::class, $registry = new ToolRegistry());

    expect(aFinaSubscriptionsServiceProvider::registerMcpTools($this->app))->toBeTrue()
        ->and($registry->toolsFor('content'))->toBe([HealthTool::class, MemberTool::class, RefundTool::class, RetryTool::class, RevokeTool::class])
        ->and($registry->rejected)->toBe([])
        ->and(array_map(static fn ($c) => (new $c())->name(), $registry->toolsFor('content')))->toBe(['subscriptions.health', 'subscriptions.member', 'subscriptions.refund', 'subscriptions.retry', 'subscriptions.revoke'])
        ->and((new HealthTool())->annotations())->toMatchArray(['readOnlyHint' => true])
        ->and((new RefundTool())->annotations())->toMatchArray(['destructiveHint' => true])
        ->and((new RetryTool())->annotations())->toMatchArray(['destructiveHint' => true])
        ->and(RefundTool::permission())->toBe('subscriptions_refund')
        ->and(RetryTool::permission())->toBe('subscriptions_refund')
        ->and(RevokeTool::permission())->toBe('subscriptions_refund')
        ->and((new RevokeTool())->annotations())->toMatchArray(['destructiveHint' => true])
        ->and(HealthTool::permission())->toBe('subscriptions_view')
        // Both can return money; taking credits back from the member costs nothing.
        ->and(array_values(array_filter($registry->toolsFor('content'), static fn ($c) => is_subclass_of($c, EvolutionCMS\eMCP\Contracts\SpendsMoney::class))))->toBe([RefundTool::class, RetryTool::class]);

    $this->app['config']->set('cms.settings.aFinaSubscriptions.mcp.enabled', false);

    expect(aFinaSubscriptionsServiceProvider::registerMcpTools($this->app))->toBeFalse();
});

it('reports past-due members through subscriptions.health, masked', function () {
    $uuid = afsubActive();
    afsubAt('2027-01-06 10:00:00');
    afsubWebhook('evt_sub_2', 'subscription.updated', afsubState($uuid, ['status' => 'past_due', 'period_start' => AFSUB_PERIOD_END,
        'period_end' => '2027-02-06T09:59:00.000Z', 'occurred_at' => '2027-01-06T09:59:10.000Z']));
    afsubDeliver();

    [$error, $health] = afsubCall(HealthTool::class, ['environment' => 'test']);

    expect($error)->toBeFalse()
        ->and($health['past_due'][0])->toMatchArray(['id' => $uuid, 'status' => 'past_due', 'email' => 'j***@e***.test', 'grace_until' => '2027-01-13T09:59:10.000Z'])
        ->and(json_encode($health))->not->toContain('jane.doe');
});

it('shows one member through subscriptions.member by id or user, masked, and refuses an unknown one', function () {
    $uuid = afsubActive();

    [, $byId] = afsubCall(MemberTool::class, ['subscription' => $uuid]);
    [, $byUser] = afsubCall(MemberTool::class, ['user' => '42', 'environment' => 'test']);
    [$error, $missing] = afsubCall(MemberTool::class, ['user' => '99']);

    expect($byId['subscription'])->toMatchArray(['id' => $uuid, 'status' => 'active', 'email' => 'j***@e***.test'])
        ->and($byUser['subscription']['id'])->toBe($uuid)
        ->and($error)->toBeTrue()
        ->and($missing)->toMatchArray(['error' => 'refused', 'refusal' => 'not_found']);
});

it('refuses the refund without mcp:destructive, and refunds once with it', function () {
    $uuid = afsubActive();
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];

    [$error, $refused] = afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent']);

    expect($error)->toBeTrue()
        ->and($refused)->toMatchArray(['error' => 'forbidden', 'status' => 403])
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($uuid)->status)->toBe('active');

    CallPermissions::$destructive = true;
    [$error, $done] = afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent']);
    afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent again']);

    expect($error)->toBeFalse()
        ->and($done)->toMatchArray(['refund_status' => 'confirmed', 'amount_minor' => 690, 'access_ended' => true])
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(Illuminate\Support\Facades\DB::table('afsub_refunds')->value('actor_id'))->toBe('mcp:1');
});

it('refuses the refund to a manager without the refund permission, even with mcp:destructive', function () {
    $uuid = afsubActive();
    CallPermissions::$destructive = true;

    [$error, $refused] = afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent']);

    expect($error)->toBeTrue()
        ->and($refused)->toMatchArray(['error' => 'forbidden', 'status' => 403])
        ->and(afsubMock()->refunds)->toBe([]);
});

it('refuses the refund without afina_refund even when the payment holds nothing to send', function () {
    $uuid = afsubRenewed();
    afsubDashboardRefund('in_2', 690, 're_dash_all');
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund'];
    CallPermissions::$destructive = true;

    [$error, $refused] = afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent']);

    expect($error)->toBeTrue()
        ->and($refused)->toMatchArray(['error' => 'forbidden', 'status' => 403])
        ->and(afsubRow($uuid)->status)->toBe('active')
        ->and(Illuminate\Support\Facades\DB::table('afsub_refunds')->count())->toBe(0);
});

it('retries a refund that failed after access ended through subscriptions.retry: both refund keys, mcp:destructive, never twice', function () {
    $uuid = afsubRenewed();
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    CallPermissions::$destructive = true;
    afsubAt('2027-01-10 12:00:00');
    afsubMock()->nextRefund = OutcomeStatus::PENDING;
    afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent']);
    afsubAt('2027-01-10 12:31:00');
    afsubRefundFailedLater('in_2');
    $args = ['subscription' => $uuid, 'period' => afsubPeriod('in_2')->uuid];

    CallPermissions::$destructive = false;
    [$noScope, $scope] = afsubCall(RetryTool::class, $args);
    CallPermissions::$destructive = true;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund'];
    [$noKey, $key] = afsubCall(RetryTool::class, $args);
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    $refundsBefore = count(afsubMock()->refunds);
    afsubMock()->nextRefund = OutcomeStatus::CONFIRMED;
    [$error, $done] = afsubCall(RetryTool::class, $args);
    [, $again] = afsubCall(RetryTool::class, $args);
    [$missing, $none] = afsubCall(RetryTool::class, ['subscription' => $uuid, 'period' => '']);

    expect($noScope)->toBeTrue()
        ->and($scope)->toMatchArray(['error' => 'forbidden'])
        ->and($noKey)->toBeTrue()
        ->and($key)->toMatchArray(['error' => 'forbidden'])
        ->and($refundsBefore)->toBe(1)
        ->and($error)->toBeFalse()
        ->and($done)->toMatchArray(['refund_status' => 'confirmed', 'amount_minor' => 690])
        ->and($again['refund_id'])->toBe($done['refund_id'])
        ->and(afsubMock()->refunds)->toHaveCount(2)
        ->and($missing)->toBeTrue()
        ->and($none)->toMatchArray(['refusal' => 'nothing_to_retry']);
});

it('asks a provider cancel never asked after a refund through subscriptions.retry, without a second refund', function () {
    $uuid = afsubInterruptedRefund();
    CallPermissions::$destructive = true;

    [$error, $done] = afsubCall(RetryTool::class, ['subscription' => $uuid, 'period' => afsubPeriod('in_2')->uuid]);

    expect($error)->toBeFalse()
        ->and($done)->toMatchArray(['refund_status' => 'confirmed', 'provider_cancel' => 'confirmed'])
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1)
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and(Illuminate\Support\Facades\DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed');
});

it('refunds with the credits decision of the agent, and decides a waiting one through subscriptions.revoke', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    CallPermissions::$destructive = true;

    [, $member] = afsubCall(MemberTool::class, ['subscription' => $uuid]);
    [$error] = afsubCall(RefundTool::class, ['subscription' => $uuid, 'reason' => 'Agent', 'revoke' => ['downloads' => 2]]);
    afsubDeliver();
    afsubDeliver();

    expect($error)->toBeFalse()
        ->and($member['subscription']['revoke_preview'])->toBe(['downloads' => ['proposed' => 12, 'quantity' => 12]])
        ->and(Illuminate\Support\Facades\DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'decided', 'revoke' => 2, 'actor_id' => 'mcp:1']);

    $this->app = afsubBoot();
    $other = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAt('2027-01-06 10:00:00');
    afsubDashboardRefund('in_1', 6900);
    afsubDeliver();
    AfsubTestCore::$loginUserId = 1;
    AfsubTestCore::$permissions = ['subscriptions_view', 'subscriptions_refund', 'afina_refund'];
    CallPermissions::$destructive = true;
    [, $member] = afsubCall(MemberTool::class, ['subscription' => $other]);
    $waiting = $member['subscription']['revocations'][0];
    [$error, $done] = afsubCall(RevokeTool::class, ['revocation' => $waiting['id'], 'revoke' => 7, 'reason' => 'Refunded in Stripe']);
    [$again, $refused] = afsubCall(RevokeTool::class, ['revocation' => $waiting['id'], 'revoke' => 1]);

    expect($waiting)->toMatchArray(['status' => 'awaiting', 'proposed' => 12, 'source' => 'outside'])
        ->and($error)->toBeFalse()
        ->and($done)->toMatchArray(['revoke' => 7, 'revision' => 1])
        ->and($again)->toBeTrue()
        ->and($refused)->toMatchArray(['refusal' => 'revocation_decided']);
});

it('lists the reasons an erasure marked for review in subscriptions.health, by id and without their text', function () {
    $uuid = afsubActive();
    $id = (int) afsubRow($uuid)->id;
    DB::table('afsub_revocations')->insert(['uuid' => 'v-1', 'subscription_id' => $id, 'period_id' => 1, 'allowance_id' => 'a', 'kind' => 'k', 'refund_id' => 'r',
        'source' => 'manager', 'refunded_minor' => 1, 'proposed' => 1, 'status' => 'decided', 'reason' => 'Jane agreed', 'observed_at' => '2026-12-07T10:00:00.000Z',
        'reason_review_at' => '2026-12-11T10:00:00.000Z']);
    $row = (int) DB::table('afsub_revocations')->value('id');

    [$error, $health] = afsubCall(HealthTool::class);

    expect($error)->toBeFalse()
        ->and($health['reason_reviews'])->toBe(['count' => 1, 'page' => 1, 'pages' => 1, 'items' => [['location' => 'afsub_revocations', 'id' => $row, 'subscription_id' => $id, 'marked_at' => '2026-12-11T10:00:00.000Z']]]);
});

<?php

use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Mcp\Tools\HealthTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\MemberTool;
use Elcreator\aFinaSubscriptions\Mcp\Tools\RefundTool;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use EvolutionCMS\eMCP\Support\CallPermissions;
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

it('registers its three tools with eMCP under subscriptions.*', function () {
    $this->app->instance(ToolRegistry::class, $registry = new ToolRegistry());

    expect(aFinaSubscriptionsServiceProvider::registerMcpTools($this->app))->toBeTrue()
        ->and($registry->toolsFor('content'))->toBe([HealthTool::class, MemberTool::class, RefundTool::class])
        ->and($registry->rejected)->toBe([])
        ->and(array_map(static fn ($c) => (new $c())->name(), $registry->toolsFor('content')))->toBe(['subscriptions.health', 'subscriptions.member', 'subscriptions.refund'])
        ->and((new HealthTool())->annotations())->toMatchArray(['readOnlyHint' => true])
        ->and((new RefundTool())->annotations())->toMatchArray(['destructiveHint' => true])
        ->and(RefundTool::permission())->toBe('subscriptions_refund')
        ->and(HealthTool::permission())->toBe('subscriptions_view');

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

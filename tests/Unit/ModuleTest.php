<?php

use Elcreator\aFinaSubscriptions\Mail\Recipients;
use Elcreator\aFinaSubscriptions\Manager\ModuleController;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Symfony\Component\HttpFoundation\Request;

const AFSUB_MEMBERSHIP_MANAGER = ['subscriptions_view', 'afina_view'];
const AFSUB_ADMIN = ['subscriptions_view', 'subscriptions_manage', 'subscriptions_refund', 'afina_view', 'afina_refund'];

beforeEach(function () {
    $this->app = afsubBoot();
    $this->app->instance(Recipients::class, new class implements Recipients {
        public function email(string $environment, string $userId): ?string
        {
            return 'jane.doe@example.test';
        }
    });
    afsubViews($this->app);
});

/** A Blade view factory over the package views, as the manager has one. */
function afsubViews(Container $app): void
{
    $files = new Filesystem();
    $compiled = AFSUB_TEST_ROOT . '/views';
    if (!is_dir($compiled)) {
        mkdir($compiled, 0775, true);
    }
    $blade = new BladeCompiler($files, $compiled);
    $resolver = new EngineResolver();
    $resolver->register('blade', static fn () => new CompilerEngine($blade, $files));
    $finder = new FileViewFinder($files, []);
    $finder->addNamespace('aFinaSubscriptions', afsubPath('views'));
    $factory = new Factory($resolver, $finder, $app['events']);
    $factory->setContainer($app);
    $factory->addExtension('blade.php', 'blade');
    $app->instance('view', $factory);
}

function afsubAs(array $permissions): void
{
    AfsubTestCore::$loginUserId = 7;
    AfsubTestCore::$permissions = $permissions;
}

function afsubGet(array $query): Symfony\Component\HttpFoundation\Response
{
    return (new ModuleController())->index(Request::create('/manager/', 'GET', $query));
}

function afsubPost(string $action, array $form): Symfony\Component\HttpFoundation\Response
{
    return (new ModuleController())->{$action}(Request::create('/manager/', 'POST', $form));
}

it('shows the plans with their prices and Stripe price ids', function () {
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);
    $page = afsubGet(['tab' => 'plans']);

    expect($page->getStatusCode())->toBe(200)
        ->and($page->getContent())->toContain('Silver, monthly')->toContain('Gold, monthly')->toContain('6.90 EUR')->toContain('69.00 EUR')
        ->toContain('price_silver_m_live')->toContain('price_gold_m')->toContain('Yearly');
});

it('lists subscribers and opens a member with the history, without refund buttons for a membership manager', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);

    $list = afsubGet(['tab' => 'subscribers', 'status' => 'active']);
    $member = afsubGet(['member' => $uuid]);

    expect($list->getContent())->toContain('#42')->toContain('j***@e***.test')->toContain('Active')->not->toContain('jane.doe')
        ->and($member->getStatusCode())->toBe(200)
        ->and($member->getContent())->toContain('History')->toContain('Period paid')->toContain('Status changed')
        ->and($member->getContent())->not->toContain('Refund last invoice and end now')->not->toContain('/refund"')->not->toContain('name="_token"');
});

it('shows the refund and withdrawal forms only to a manager who may refund', function () {
    $uuid = afsubActive();
    $_SESSION['_token'] = 'csrf-demo';
    afsubAs(AFSUB_ADMIN);
    $page = afsubGet(['member' => $uuid])->getContent();
    afsubAs(['subscriptions_view', 'subscriptions_refund']);
    $withoutKernelKey = afsubGet(['member' => $uuid])->getContent();
    unset($_SESSION['_token']);

    expect($page)->toContain('Refund last invoice and end now')->toContain('/modules/' . md5('aFinaSubscriptions') . '/refund')
        ->toContain('value="csrf-demo"')->toContain('Carry out a withdrawal')
        ->and($withoutKernelKey)->not->toContain('Refund last invoice and end now');
});

it('denies the module without subscriptions_view', function () {
    afsubAs(['afina_view']);

    expect(afsubGet([])->getStatusCode())->toBe(403);
});

it('refuses a refund posted by a membership manager and changes nothing', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);

    $response = afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Forged form']);

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getContent())->toContain('You may not refund')
        ->and(afsubMock()->refunds)->toBe([])
        ->and(afsubRow($uuid)->status)->toBe('active');
});

it('refunds the last invoice with a reason and ends access, and asks for a reason first', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_ADMIN);

    $missing = afsubPost('refund', ['subscription' => $uuid, 'reason' => ' ']);
    $done = afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Customer request']);
    $after = afsubGet(['member' => $uuid, 'notice' => 'refunded'])->getContent();

    expect($missing->getStatusCode())->toBe(422)
        ->and($missing->getContent())->toContain('Give a reason for the refund.')
        ->and($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toBe('/modules/' . md5('aFinaSubscriptions') . '?member=' . $uuid . '&notice=refunded')
        ->and(afsubRow($uuid)->status)->toBe('ended')
        ->and(afsubMock()->refunds)->toHaveCount(1)
        ->and($after)->toContain('The last period was refunded and access ended.')->toContain('Customer request')->toContain('Ended');
});

it('carries out a withdrawal declared in the form, in UTC', function () {
    $uuid = afsubActive();
    $open = afsubCheckout('gold-monthly', 43, 'f43');
    afsubAs(AFSUB_ADMIN);
    afsubAt('2026-12-09 10:00:00');

    $done = afsubPost('withdraw', ['subscription' => $uuid, 'withdrawn_at' => '2026-12-08T09:59', 'reason' => 'Withdrawal form']);
    $late = afsubPost('withdraw', ['subscription' => $open, 'withdrawn_at' => '2026-12-08T09:59', 'reason' => 'x']);

    expect($done->getStatusCode())->toBe(303)
        ->and(DB::table('afsub_refunds')->value('withdrawn_at'))->toBe('2026-12-08T09:59:00.000Z')
        ->and($late->getStatusCode())->toBe(422);
});

it('registers the permissions, gives the administrator all three and adds a membership manager without refund keys', function () {
    Schema::create('permissions_groups', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('lang_key')->default('');
        $t->timestamps();
    });
    Schema::create('permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('key')->unique();
        $t->string('lang_key')->default('');
        $t->integer('group_id')->nullable();
        $t->integer('disabled')->default(0);
        $t->timestamps();
    });
    Schema::create('role_permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->integer('role_id');
        $t->string('permission');
        $t->timestamps();
    });
    Schema::create('user_roles', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name', 50)->default('');
        $t->string('description')->default('');
    });
    DB::table('user_roles')->insert(['name' => 'Administrator', 'description' => 'Site administrator']);

    $migration = require afsubPath('database/migrations/2026_12_10_000002_add_afsub_permissions.php');
    $migration->up();
    $migration->up();
    $role = DB::table('user_roles')->where('name', 'Membership manager')->value('id');
    $grants = static fn (int $id) => DB::table('role_permissions')->where('role_id', $id)->orderBy('permission')->pluck('permission')->all();

    expect(DB::table('permissions')->orderBy('key')->pluck('key')->all())->toBe(['subscriptions_manage', 'subscriptions_refund', 'subscriptions_view'])
        ->and($grants(1))->toBe(['subscriptions_manage', 'subscriptions_refund', 'subscriptions_view'])
        ->and(DB::table('user_roles')->count())->toBe(2)
        ->and($grants((int) $role))->toBe(['afina_view', 'change_password', 'exec_module', 'frames', 'home', 'logout', 'subscriptions_view'])
        ->and($grants((int) $role))->not->toContain('afina_refund')->not->toContain('subscriptions_refund');
});

it('warns when the provider did not take the cancel after a refund', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_ADMIN);
    afsubMock()->subscriptions = [];

    $done = afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Customer request']);
    $page = afsubGet(['member' => $uuid, 'notice' => 'cancel_failed'])->getContent();

    expect($done->headers->get('Location'))->toEndWith('&notice=cancel_failed')
        ->and($page)->toContain('did not take the cancel')->toContain('Provider cancel: rejected');
});

it('tells a pending provider cancel apart and shows it on the member page until it is confirmed', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_ADMIN);
    afsubMock()->nextSubscriptionOutcome = Elcreator\aFina\Finance\Data\OutcomeStatus::PENDING;

    $done = afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Customer request']);
    $page = afsubGet(['member' => $uuid])->getContent();

    expect($done->headers->get('Location'))->toEndWith('&notice=cancel_pending')
        ->and($page)->toContain('Provider cancel: pending')->toContain('has not confirmed the cancel yet');
});

it('offers a retry for a cancel the provider did not take, and asks only that period again', function () {
    $uuid = afsubActive();
    afsubAs(AFSUB_ADMIN);
    $remote = afsubMock()->subscriptions;
    afsubMock()->subscriptions = [];
    afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Customer request']);
    $page = afsubGet(['member' => $uuid])->getContent();
    afsubMock()->subscriptions = $remote;

    $done = afsubPost('retry', ['subscription' => $uuid, 'period' => DB::table('afsub_periods')->value('uuid')]);

    expect($page)->toContain('/retry"')->toContain('The provider did not cancel')
        ->and($done->headers->get('Location'))->toEndWith('&notice=retried')
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed')
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('boots: registers the module views, the consent listener and the MCP tools', function () {
    require_once dirname(__DIR__) . '/Support/McpStubs.php';
    $this->app->instance(EvolutionCMS\eMCP\Services\ToolRegistry::class, $registry = new EvolutionCMS\eMCP\Services\ToolRegistry());

    (new Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider($this->app))->boot();

    expect($this->app['events']->hasListeners(Elcreator\aFinaSubscriptions\Withdrawal\Consents::RECORDED_EVENT))->toBeTrue()
        ->and($registry->toolsFor('content'))->toHaveCount(5)
        ->and($this->app['view']->exists('aFinaSubscriptions::manager.page'))->toBeTrue();
});

it('pages the subscriber list with links that replace the current page', function () {
    $uuid = afsubActive();
    $row = (array) afsubRow($uuid);
    unset($row['id']);
    foreach (range(1, 2 * Elcreator\aFinaSubscriptions\Admin\Reads::PAGE_SIZE) as $n) {
        DB::table('afsub_subscriptions')->insert(['uuid' => 'copy-' . $n, 'subscription_ref' => 'sub_copy_' . $n, 'intent_key' => 'copy-' . $n] + $row);
    }
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);

    $page = afsubGet(['tab' => 'subscribers', 'status' => 'active', 'page' => '2'])->getContent();

    expect($page)->toContain('status=active&amp;page=1&amp;tab=subscribers')->toContain('status=active&amp;page=3&amp;tab=subscribers')
        ->not->toContain('page=2&amp;tab=subscribers');
});

it('shows a provider cancel never asked after a refund with a Retry that asks it once', function () {
    $uuid = afsubInterruptedRefund();
    afsubAs(AFSUB_ADMIN);
    $page = afsubGet(['member' => $uuid])->getContent();

    $done = afsubPost('retry', ['subscription' => $uuid, 'period' => afsubPeriod('in_2')->uuid]);

    expect($page)->toContain('the provider cancel was never asked')->toContain('/retry"')
        ->and($done->headers->get('Location'))->toEndWith('&notice=retried')
        ->and(DB::table('afsub_refunds')->value('provider_cancel'))->toBe('confirmed')
        ->and(collect(afsubMock()->subscriptionCalls)->where('method', 'cancel')->count())->toBe(1)
        ->and(afsubMock()->refunds)->toHaveCount(1);
});

it('refunds with the credits of the form and lets a manager decide credits a dashboard refund waits for', function () {
    $uuid = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAs(AFSUB_ADMIN);
    $page = afsubGet(['member' => $uuid])->getContent();

    expect($page)->toContain('name="revoke[downloads]"')->toContain('value="12"');

    afsubPost('refund', ['subscription' => $uuid, 'reason' => 'Mistake', 'revoke' => ['downloads' => '3']]);

    expect(DB::table('afsub_refunds')->value('revoke'))->toBe('{"downloads":3}');

    $this->app = afsubBoot();
    afsubViews($this->app);
    $other = afsubActive('silver-yearly', 'price_silver_y', 6900);
    afsubAt('2027-01-06 10:00:00');
    afsubDashboardRefund('in_1', 3450);
    afsubDeliver();
    afsubAs(AFSUB_ADMIN);
    $page = afsubGet(['member' => $other])->getContent();
    $id = DB::table('afsub_revocations')->value('uuid');

    expect($page)->toContain('Waits for your decision')->toContain('value="' . $id . '"')->toContain('value="6"');

    $bad = afsubPost('revoke', ['subscription' => $other, 'revocation' => $id, 'revoke' => 'x']);
    $done = afsubPost('revoke', ['subscription' => $other, 'revocation' => $id, 'revoke' => '6', 'reason' => 'Half refunded']);

    expect($bad->getStatusCode())->toBe(422)
        ->and($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('notice=revoked')
        ->and(DB::table('afsub_revocations')->first())->toMatchObject(['status' => 'decided', 'revoke' => 6, 'actor_id' => 'manager:7'])
        ->and(afsubEvents('AllowanceRevoked'))->toHaveCount(1);

    afsubAs(AFSUB_MEMBERSHIP_MANAGER);

    expect(afsubPost('revoke', ['subscription' => $other, 'revocation' => $id, 'revoke' => '1'])->getStatusCode())->toBe(403);
});

it('marks a subscription whose erasure waits for it on the member page, and an erased one', function () {
    $uuid = afsubActive();
    $data = new Elcreator\aFinaSubscriptions\Privacy\SubjectData(new Elcreator\aFinaSubscriptions\Support\SystemClock());
    $data->erase('42', 'admin:1', 'Art. 17 request');
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);
    $waiting = afsubGet(['member' => $uuid])->getContent();

    DB::table('afsub_subscriptions')->update(['status' => 'ended', 'provider_status' => 'canceled']);
    $data->erase('42', 'admin:1', 'Art. 17 request');
    $erased = afsubGet(['member' => $uuid])->getContent();

    expect($waiting)->toContain('Erasure requested')->not->toContain('<th>Erased</th>')
        ->and($erased)->toContain('<th>Erased</th>')->not->toContain('Erasure requested');
});

it('lists the reasons marked for review on the module page and clears one for a manager who may manage', function () {
    $uuid = afsubActive();
    $id = (int) afsubRow($uuid)->id;
    DB::table('afsub_revocations')->insert(['uuid' => 'v-1', 'subscription_id' => $id, 'period_id' => 1, 'allowance_id' => 'a', 'kind' => 'k', 'refund_id' => 'r',
        'source' => 'manager', 'refunded_minor' => 1, 'proposed' => 1, 'status' => 'decided', 'reason' => 'Jane agreed', 'observed_at' => '2026-12-07T10:00:00.000Z',
        'reason_review_at' => '2026-12-11T10:00:00.000Z']);
    $row = (int) DB::table('afsub_revocations')->value('id');
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);

    $viewer = afsubGet(['tab' => 'reasons']);
    $denied = afsubPost('clearReason', ['table' => 'afsub_revocations', 'id' => (string) $row]);
    afsubAs(AFSUB_ADMIN);
    $manager = afsubGet(['tab' => 'reasons'])->getContent();
    $cleared = afsubPost('clearReason', ['table' => 'afsub_revocations', 'id' => (string) $row]);
    $again = afsubPost('clearReason', ['table' => 'afsub_revocations', 'id' => (string) $row]);

    expect($viewer->getContent())->toContain('Jane agreed')->not->toContain('/clear-reason')
        ->and($denied->getStatusCode())->toBe(403)
        ->and(DB::table('afsub_revocations')->where('id', $row)->value('reason'))->toBeNull()
        ->and($manager)->toContain('Jane agreed')->toContain('/modules/' . md5('aFinaSubscriptions') . '/clear-reason')
        ->and($cleared->getStatusCode())->toBe(303)
        ->and($cleared->headers->get('Location'))->toContain('notice=reason_cleared')
        ->and(DB::table('afsub_history')->where('subscription_id', $id)->where('kind', 'reason_cleared')->value('actor_id'))->toBe('manager:7')
        ->and($again->getStatusCode())->toBe(422)
        ->and(afsubGet(['tab' => 'reasons'])->getContent())->not->toContain('Jane agreed');
});

it('warns that subscriptions may be opened without an address until the rule is on', function () {
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);
    $uuid = afsubActive();
    DB::table('afsub_addresses')->delete();
    $on = afsubGet([])->getContent();
    $warning = 'Subscriptions may be opened without the payer';
    DB::table('afina_order_address_rule')->update(['enforced_at' => null]);

    expect($on)->not->toContain($warning)
        ->and(afsubGet([])->getContent())->toContain('1 of the newest 1 lack one (country 1, street 1, city 1)')
        ->and(afsubGet(['tab' => 'plans'])->getContent())->toContain('of the newest 1 lack one')
        ->and(afsubGet(['member' => $uuid])->getContent())->not->toContain($warning);
})->skip(!class_exists(Elcreator\aFina\Addresses\AddressRule::class), 'needs an aFina with the address rule');

it('warns while the address rule is off also when no newest subscription lacks an address', function () {
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);
    DB::table('afina_order_address_rule')->update(['enforced_at' => null]);
    $empty = afsubGet([])->getContent();
    afsubActive();

    foreach ([$empty, afsubGet([])->getContent(), afsubGet(['tab' => 'plans'])->getContent(), afsubGet(['tab' => 'reasons'])->getContent()] as $page) {
        expect($page)->toContain('Subscriptions may be opened without the payer')->not->toContain('of the newest');
    }
})->skip(!class_exists(Elcreator\aFina\Addresses\AddressRule::class), 'needs an aFina with the address rule');

it('warns about missing holiday lists on every view except Member, and shows the end of the window in its own zone', function () {
    afsubAs(AFSUB_MEMBERSHIP_MANAGER);
    AfsubTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $uuid = afsubActive();
    DB::table('afsub_consents')->update(['buyer_country' => 'DE']);
    $warning = 'Some public holidays may not extend the withdrawal period';
    $list = afsubGet([])->getContent();
    $member = afsubGet(['member' => $uuid])->getContent();
    $this->app->instance(Elcreator\aFinaSubscriptions\Withdrawal\Holidays::class, new Elcreator\aFinaSubscriptions\Withdrawal\Holidays('SK', ['DE' => ['10-03']]));
    $this->app->forgetInstance(Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalReview::class);
    $this->app->forgetInstance(Elcreator\aFinaSubscriptions\Admin\Reads::class);

    expect($list)->toContain($warning)->toContain('withdrawal.seller_country')->toContain('No holiday list checked for this period: DE.')
        ->and($member)->not->toContain($warning)->toContain('runs until 2026-12-21 23:59 (Europe/Bratislava)')
        ->and(afsubGet([])->getContent())->not->toContain($warning);
});

it('opens the module when the address of a form is reloaded, for every form', function () {
    $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/manager.php');
    preg_match_all("~Route::post\\('/([^']+)'~", $routes, $forms);
    preg_match("~where\\('action', '([^']+)'\\)~", $routes, $reloaded);

    expect($forms[1])->not->toBeEmpty()->and(explode('|', $reloaded[1]))->toEqualCanonicalizing($forms[1]);

    foreach ($forms[1] as $form) {
        $answer = (new ModuleController())->reload(Request::create('/manager/'), $form);

        expect($answer->getStatusCode())->toBe(303)
            ->and($answer->headers->get('Location'))->toEndWith($form === 'clear-reason' ? '?tab=reasons' : md5('aFinaSubscriptions'));
    }
});

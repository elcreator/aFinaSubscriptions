<?php

use Elcreator\aFinaSubscriptions\Events\MembershipContract;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = afsubBoot();
});

/** The provider moved the subscription to the yearly silver price and its prorated invoice was paid. */
function afsubYearlyPaid(string $uuid, string $suffix = ''): void
{
    afsubWebhook('evt_sub_y' . $suffix, 'subscription.updated', afsubState($uuid, ['price' => 'price_silver_y', 'occurred_at' => '2026-12-06T10:00:20.000Z']));
    afsubWebhook('evt_in_y' . $suffix, 'invoice.paid', afsubInvoice('in_y', $uuid, ['billing_reason' => 'update', 'amount_minor' => 6210, 'price' => 'price_silver_y',
        'period_start' => '2026-12-06T10:00:00.000Z', 'period_end' => '2027-12-06T10:00:00.000Z', 'occurred_at' => '2026-12-06T10:00:30.000Z']));
    afsubDeliver();
}

it('publishes a new revision with the same level when another plan of that level gives it, and nothing on a repeat', function () {
    $uuid = afsubActive();
    afsubYearlyPaid($uuid);

    $events = afsubEvents(MembershipContract::TYPE);

    expect($events)->toHaveCount(2)
        ->and($events[1]->payload)->toMatchArray(['level' => 'silver', 'previous_level' => 'silver', 'past_due' => false, 'reason' => 'plan_changed',
            'revision' => 2, 'plan_code' => 'silver-yearly', 'subscription_id' => $uuid])
        ->and(afsubMember())->toMatchObject(['level' => 'silver', 'plan_code' => 'silver-yearly', 'subscription_uuid' => $uuid, 'revision' => 2]);

    // A redelivered state and invoice, and a deadline pass, change nothing.
    afsubYearlyPaid($uuid, '_again');
    $this->app->make(\Elcreator\aFinaSubscriptions\Subscriptions\StateApplier::class)->expire((int) afsubRow($uuid)->id);

    expect(afsubEvents(MembershipContract::TYPE))->toHaveCount(2);
});

it('fills the plan of a member stored before it was kept without publishing anything', function () {
    $uuid = afsubActive();
    DB::table('afsub_members')->update(['plan_code' => null, 'subscription_uuid' => null]);

    afsubWebhook('evt_sub_same', 'subscription.updated', afsubState($uuid, ['occurred_at' => '2026-12-06T10:00:20.000Z', 'cancel_at_period_end' => true]));
    afsubDeliver();

    expect(afsubEvents(MembershipContract::TYPE))->toHaveCount(1)
        ->and(afsubMember())->toMatchObject(['plan_code' => 'silver-monthly', 'subscription_uuid' => $uuid, 'revision' => 1]);
});

it('backfills the granting plan of members from before it was kept, so their first plan change is told', function () {
    $uuid = afsubActive();
    DB::table('afsub_members')->update(['plan_code' => null, 'subscription_uuid' => null]);

    (require afsubPath('database/migrations/2026_12_11_000002_add_afsub_r03.php'))->up();

    expect(afsubMember())->toMatchObject(['plan_code' => 'silver-monthly', 'subscription_uuid' => $uuid, 'revision' => 1]);

    afsubYearlyPaid($uuid);

    expect(afsubEvents(MembershipContract::TYPE))->toHaveCount(2)
        ->and(afsubEvents(MembershipContract::TYPE)[1]->payload)->toMatchArray(['reason' => 'plan_changed', 'plan_code' => 'silver-yearly']);
});

it('leaves the backfill to the next sync when the plan config is invalid, without failing the migration', function () {
    afsubActive();
    DB::table('afsub_members')->update(['plan_code' => null, 'subscription_uuid' => null]);
    $this->app->forgetInstance(\Elcreator\aFinaSubscriptions\Members\Members::class);
    $this->app->singleton(\Elcreator\aFinaSubscriptions\Plans\PlanCatalog::class,
        static fn () => \Elcreator\aFinaSubscriptions\Plans\PlanCatalog::fromConfig(['silver'], ['broken' => []]));

    (require afsubPath('database/migrations/2026_12_11_000002_add_afsub_r03.php'))->up();

    expect(afsubMember())->toMatchObject(['plan_code' => null, 'level' => 'silver']);
});

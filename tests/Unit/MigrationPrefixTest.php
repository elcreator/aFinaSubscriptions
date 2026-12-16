<?php

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

it('runs every migration on a site with a table prefix and backfills the ended access date', function () {
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());

    $files = glob(afsubPath('database/migrations/*.php')) ?: [];
    sort($files);

    foreach ($files as $file) {
        $migration = require $file;

        if (str_contains($file, 'add_afsub_refund_followups')) {
            // Only the two columns the backfill reads matter here.
            afsubInsertBare('afsub_subscriptions', ['id' => 7, 'revoked_at' => '2026-12-06T10:00:00.000Z']);
            afsubInsertBare('afsub_refunds', ['id' => 1, 'subscription_id' => 7, 'provider_cancel' => 'done']);
            afsubInsertBare('afsub_refunds', ['id' => 2, 'subscription_id' => 7, 'provider_cancel' => null]);
        }

        $migration->up();
    }

    expect(DB::table('afsub_refunds')->orderBy('id')->pluck('ended_access_at', 'id')->all())
        ->toBe([1 => '2026-12-06T10:00:00.000Z', 2 => null]);
});

/** Inserts a row, filling the required columns the test does not care about. */
function afsubInsertBare(string $table, array $values): void
{
    foreach (DB::getSchemaBuilder()->getColumns($table) as $column) {
        if (!$column['nullable'] && $column['default'] === null && !$column['auto_increment']) {
            $values += [$column['name'] => $table . '-' . $column['name'] . '-' . ($values['id'] ?? 0)];
        }
    }

    DB::table($table)->insert($values);
}

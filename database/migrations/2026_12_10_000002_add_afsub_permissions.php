<?php

use Carbon\Carbon;
use Elcreator\aFinaSubscriptions\Security\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers the package's manager permissions, gives the Administrator role (id 1) all three, and adds the role
 * "Membership manager": the manager shell, modules, subscriptions_view and aFina's afina_view (payments and
 * deliveries), never a refund key. aFina's own afina_refund stays an explicit grant of the site owner.
 *
 * Re-runnable; a unique-key race counts as done. Does nothing where the core permission tables are absent.
 */
return new class extends Migration {
    public $withinTransaction = false;

    /** What any manager role needs to open the manager and run a routing module (RoutingModuleAccess: exec_module). */
    private const MANAGER_BASICS = ['frames', 'home', 'logout', 'change_password', 'exec_module'];

    public function up(): void
    {
        if (!Schema::hasTable('permissions_groups') || !Schema::hasTable('permissions')) {
            return;
        }

        $groupId = $this->group();

        foreach (Permissions::ALL as $key => $meta) {
            $attributes = $meta + ['group_id' => $groupId, 'disabled' => 0, 'updated_at' => Carbon::now()];

            if (DB::table('permissions')->where('key', $key)->exists()) {
                DB::table('permissions')->where('key', $key)->update($attributes);
            } else {
                try {
                    DB::table('permissions')->insert($attributes + ['key' => $key, 'created_at' => Carbon::now()]);
                } catch (QueryException) {
                    DB::table('permissions')->where('key', $key)->update($attributes);
                }
            }
        }

        if (!Schema::hasTable('role_permissions')) {
            return;
        }

        foreach (Permissions::ADMINISTRATOR_DEFAULTS as $key) {
            $this->grant(1, $key);
        }

        if (Schema::hasTable('user_roles')) {
            $role = $this->membershipManager();

            foreach ([...self::MANAGER_BASICS, ...Permissions::MEMBERSHIP_MANAGER] as $key) {
                $this->grant($role, $key);
            }
        }
    }

    public function down(): void
    {
        $keys = array_keys(Permissions::ALL);

        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->whereIn('permission', $keys)->delete();
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->whereIn('key', $keys)->delete();
        }

        if (Schema::hasTable('permissions_groups') && Schema::hasTable('permissions')) {
            $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

            if ($group && !DB::table('permissions')->where('group_id', $group->id)->exists()) {
                DB::table('permissions_groups')->where('id', $group->id)->delete();
            }
        }
    }

    private function group(): int
    {
        $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

        if ($group) {
            return (int) $group->id;
        }

        try {
            return (int) DB::table('permissions_groups')->insertGetId([
                'name' => Permissions::GROUP,
                'lang_key' => 'aFinaSubscriptions::global.permissions_group',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (QueryException $e) {
            $group = DB::table('permissions_groups')->where('name', Permissions::GROUP)->first();

            return $group ? (int) $group->id : throw $e;
        }
    }

    /** The role by name, created once; one the owner already has under that name only gets the keys it lacks. */
    private function membershipManager(): int
    {
        $id = DB::table('user_roles')->where('name', Permissions::MEMBERSHIP_MANAGER_ROLE)->value('id');

        return $id !== null ? (int) $id : (int) DB::table('user_roles')->insertGetId([
            'name' => Permissions::MEMBERSHIP_MANAGER_ROLE,
            'description' => 'Subscribers, their payments and deliveries; no refunds.',
        ]);
    }

    private function grant(int $role, string $permission): void
    {
        if (DB::table('role_permissions')->where('role_id', $role)->where('permission', $permission)->exists()) {
            return;
        }

        try {
            DB::table('role_permissions')->insert([
                'role_id' => $role,
                'permission' => $permission,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        } catch (QueryException) {
            // A concurrent run inserted it first.
        }
    }
};

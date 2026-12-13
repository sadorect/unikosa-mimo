<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            'manage members',
            'manage sets',
            'manage chapters',
            'manage events',
            'manage blog',
            'manage forum',
            'manage jobs',
            'manage business listings',
            'manage campaigns',
            'manage payments',
            'manage settings',
            'moderate content',
            'view financial reports',
            'manage gallery',
            'moderate events',
            'manage elections',
            'moderate elections',
            'manage loans',
            'review loans',
            'disburse loans',
            'publish loan defaults',
            'view dues balances',
            'view set dues balances',
            'manage dues',
        ];

        // firstOrCreate, not create: several permissions ('moderate events', the
        // election ones) are already introduced by migrations, so a plain create
        // collides on any freshly-migrated database.
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])
            ->syncPermissions(Permission::all());

        $this->defaults('set_representative', ['manage members', 'manage events']);

        $this->defaults('chapter_head', ['manage events']);

        $this->defaults('content_moderator', ['moderate content', 'manage forum', 'manage blog', 'moderate events', 'moderate elections']);

        // finance_admin administers a fund but never publishes a defaulter:
        // 'publish loan defaults' is a reputational sanction and stays with
        // super_admin.
        $this->defaults('finance_admin', ['manage campaigns', 'manage payments', 'view financial reports', 'manage settings', 'manage loans', 'view dues balances', 'manage dues']);

        $this->defaults('loan_officer', ['review loans', 'manage loans']);

        $this->defaults('loan_disburser', ['disburse loans']);

        Role::firstOrCreate(['name' => 'member', 'guard_name' => 'web']);
    }

    /**
     * A role gets its default permissions only when it is first created.
     * After that a super admin owns them (Roles & Permissions in the admin), so
     * re-running the seeder must never undo their choices. The migrations that
     * introduce new permissions grant them to roles themselves.
     */
    private function defaults(string $name, array $permissions): void
    {
        $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

        if ($role->wasRecentlyCreated) {
            $role->syncPermissions($permissions);
        }
    }
}

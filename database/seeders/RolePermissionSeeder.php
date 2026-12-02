<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $tabs = collect(config('access.catalog', []))->flatten(1)->pluck('key');
        $permissions = $tabs->map(fn ($tab) => Permission::findOrCreate($tab.'.view', 'api'));

        foreach (['super_admin', 'admin', 'user', 'manager'] as $name) {
            Role::findOrCreate($name, 'api');
        }

        // Administrators always have access to every tab.
        Role::findByName('super_admin', 'api')->syncPermissions($permissions);
        Role::findByName('admin', 'api')->syncPermissions($permissions);

        // Customers get the shared workspace tabs by default. Administration
        // tabs (API client, markup, users) remain administrator-only unless a
        // Super Admin grants them to the role.
        $customerPermissions = collect(config('access.customer_defaults', []))
            ->map(fn ($tab) => $tab.'.view')
            ->filter(fn ($name) => $permissions->contains('name', $name))
            ->values();

        foreach (['user', 'manager'] as $name) {
            Role::findByName($name, 'api')->syncPermissions($customerPermissions);
        }

        // Keep every account aligned with its account_type role.
        foreach (User::query()->get() as $user) {
            $role = Role::findOrCreate($user->account_type ?: 'user', 'api');
            $user->syncRoles([$role]);
        }
    }
}

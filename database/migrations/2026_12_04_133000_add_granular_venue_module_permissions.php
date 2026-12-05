<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'venues.create',
            'venues.edit',
            'modules.create',
            'modules.edit',
        ];

        foreach ($permissions as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        // Default statewide managers keep all 4 permissions; DLC can be granted any of them individually via Roles UI
        foreach (['super-admin', 'pmu'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role) {
                $role->givePermissionTo($permissions);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::whereIn('name', [
            'venues.create',
            'venues.edit',
            'modules.create',
            'modules.edit',
        ])->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

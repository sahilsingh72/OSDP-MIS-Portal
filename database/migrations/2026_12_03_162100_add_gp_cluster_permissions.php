<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $viewPerm = Permission::findOrCreate('gp-clusters.view');
        $managePerm = Permission::findOrCreate('gp-clusters.manage');
        $configPerm = Permission::findOrCreate('gp-clusters.configure');

        foreach (['super-admin', 'pmu'] as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->givePermissionTo([$viewPerm, $managePerm, $configPerm]);
            }
        }

        $dcRole = Role::where('name', 'district-coordinator')->first();
        if ($dcRole) {
            $dcRole->givePermissionTo([$viewPerm, $managePerm]);
        }

        foreach (['ocac', 'field-monitor', 'field-trainer'] as $readRole) {
            $role = Role::where('name', $readRole)->first();
            if ($role) {
                $role->givePermissionTo($viewPerm);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::whereIn('name', ['gp-clusters.view', 'gp-clusters.manage', 'gp-clusters.configure'])->delete();
    }
};

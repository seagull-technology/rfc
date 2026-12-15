<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Grant only the new permission on existing installations, preserving custom role assignments. */
class ApplicantPicturePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::findOrCreate('entities.manage-logo', 'web');

        Role::query()
            ->whereNull('entity_id')
            ->where('guard_name', 'web')
            ->whereIn('name', ['super_admin', 'platform_admin', 'rfc_admin'])
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

<?php

namespace Tests\Fixtures;

use App\Models\Entity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class AccountFixtures
{
    public function create(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Account fixtures require an in-memory test database.');
        }

        $roles = Role::query()->whereNull('entity_id')->get()->keyBy('name')->all();
        $this->seedInitialSuperAdmin($roles);
        $this->seedInitialRfcOwner($roles);
    }

    /**
     * @param  array<string, Role>  $roles
     */
    private function seedInitialSuperAdmin(array $roles): void
    {
        $adminEntity = Entity::query()->where('code', 'platform-administration')->firstOrFail();

        $user = User::query()->firstOrNew([
            'email' => 'superadmin@rfc.local',
        ]);

        $user->fill([
            'name' => 'Platform Super Admin',
            'username' => 'superadmin',
            'national_id' => '9999999999',
            'phone' => '0790000099',
            'status' => 'active',
        ]);

        if (! $user->exists) {
            $user->password = Hash::make('Admin@12345');
        }

        $user->save();

        $user->entities()->syncWithoutDetaching([
            $adminEntity->getKey() => [
                'job_title' => 'Platform Super Admin',
                'is_primary' => true,
                'status' => 'active',
                'joined_at' => now(),
            ],
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($adminEntity->getKey());

        try {
            $user->assignRole($roles['super_admin']);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }

    /**
     * @param  array<string, Role>  $roles
     */
    private function seedInitialRfcOwner(array $roles): void
    {
        $rfcEntity = Entity::query()->where('code', 'rfc-jordan')->firstOrFail();

        $user = User::query()->firstOrNew([
            'email' => 'ref@ref.test',
        ]);

        $user->fill([
            'name' => 'RFC Owner Account',
            'username' => 'rfc_owner',
            'national_id' => '2000012345',
            'phone' => '0791231233',
            'status' => 'active',
            'registration_type' => 'staff',
        ]);

        if (! $user->exists) {
            $user->password = Hash::make('Admin@12345');
        }

        $user->save();

        $user->entities()->syncWithoutDetaching([
            $rfcEntity->getKey() => [
                'job_title' => 'RFC Project Owner',
                'is_primary' => true,
                'status' => 'active',
                'joined_at' => now(),
            ],
        ]);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($rfcEntity->getKey());

        try {
            $user->assignRole([
                $roles['rfc_admin'],
                $roles['rfc_intake_officer'],
                $roles['rfc_reviewer'],
                $roles['rfc_approver'],
            ]);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }
}

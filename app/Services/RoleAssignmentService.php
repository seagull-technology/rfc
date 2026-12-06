<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleAssignmentService
{
    /**
     * @return Collection<int, Role>
     */
    public function allowedRolesForEntity(Entity $entity): Collection
    {
        $entity->loadMissing('group.roles');

        return $entity->group->roles->sortBy('name')->values();
    }

    public function assignToEntity(User $user, Entity $entity, string $roleName): void
    {
        $allowedRole = $this->allowedRolesForEntity($entity)->firstWhere('name', $roleName);

        if (! $allowedRole) {
            throw new RuntimeException("Role [{$roleName}] is not allowed for group [{$entity->group->code}].");
        }

        $grants = DB::table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_type', $user->getMorphClass())->where('model_id', $user->id);
        $support = 'rfc_it_support';
        if ($roleName === $support) {
            $invalid = $entity->code !== 'rfc-jordan'
                || $entity->group->code !== 'rfc'
                || $user->registration_type !== 'staff'
                || DB::table('entity_user')->where('user_id', $user->id)->where('entity_id', '!=', $entity->id)->exists()
                || DB::table('model_has_permissions')->where('model_type', $user->getMorphClass())->where('model_id', $user->id)->exists()
                || $grants->where('roles.name', '!=', $support)->exists();
        } else {
            $invalid = $grants->where('roles.name', $support)->exists();
        }
        if ($invalid) {
            throw ValidationException::withMessages(['roles' => __('staff.exclusive')]);
        }

        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->whereNull('entity_id')
            ->firstOrFail();

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            $user->assignRole($role);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }

    public function removeFromEntity(User $user, Entity $entity, string $roleName): void
    {
        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->whereNull('entity_id')
            ->first();

        if (! $role) {
            return;
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            $user->removeRole($role);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }
}

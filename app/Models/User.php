<?php

namespace App\Models;

use App\Models\Concerns\ProtectsRegistrationIdentity;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, ProtectsRegistrationIdentity, SoftDeletes;

    protected string $guard_name = 'web';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'national_id',
        'phone',
        'status',
        'registration_type',
        'password',
        'must_change_password',
        'invitation_sent_at',
        'password_changed_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'invitation_sent_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function entities(): BelongsToMany
    {
        return $this->belongsToMany(Entity::class, 'entity_user')
            ->withPivot([
                'job_title',
                'is_primary',
                'status',
                'joined_at',
                'left_at',
            ])
            ->withTimestamps();
    }

    public function roleAssignmentAudits(): HasMany
    {
        return $this->hasMany(UserRoleAssignmentAudit::class)->latest();
    }

    public function roleAssignmentChangesMade(): HasMany
    {
        return $this->hasMany(UserRoleAssignmentAudit::class, 'changed_by_user_id')->latest();
    }

    public function primaryEntity(): ?Entity
    {
        $contextEntityId = app(PermissionRegistrar::class)->getPermissionsTeamId();

        if ($contextEntityId !== null) {
            $contextEntity = $this->entities()
                ->wherePivot('status', 'active')
                ->whereKey($contextEntityId)
                ->first();

            if ($contextEntity) {
                return $contextEntity;
            }
        }

        return $this->entities()
            ->wherePivot('status', 'active')
            ->orderByDesc('entity_user.is_primary')
            ->orderBy('entities.name_en')
            ->first();
    }

    /**
     * @return Collection<int, Entity>
     */
    public function availableEntities(): Collection
    {
        return $this->entities()
            ->with('group')
            ->wherePivot('status', 'active')
            ->orderByDesc('entity_user.is_primary')
            ->orderBy('entities.name_en')
            ->get();
    }

    public function staffPhotoPath(): string
    {
        return 'staff-photos/'.$this->getKey().'.jpg';
    }

    public function displayName(): string
    {
        return $this->name ?: $this->email;
    }

    public function routeNotificationForSms(mixed $notification = null): ?string
    {
        return $this->phone;
    }

    /**
     * @return Collection<int, string>
     */
    public function roleNamesForEntity(?Entity $entity): Collection
    {
        if (! $entity) {
            return collect();
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            return $this->getRoleNames();
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }

    public function canAccessAdminPanel(?Entity $entity = null): bool
    {
        $entity ??= $this->primaryEntity();

        if (! $entity) {
            return false;
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            return $this->can('access.admin-panel');
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }

    public function canForEntity(?Entity $entity, string $permission): bool
    {
        if (! $entity) {
            return false;
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($entity->getKey());

        try {
            return $this->can($permission);
        } finally {
            $registrar->setPermissionsTeamId(null);
        }
    }

    public function isPrimaryActiveMemberOf(?Entity $entity): bool
    {
        if (! $entity) {
            return false;
        }

        return $this->entities()
            ->whereKey($entity->getKey())
            ->wherePivot('status', 'active')
            ->wherePivot('is_primary', true)
            ->exists();
    }

    public function canViewCompanyEmployees(?Entity $entity): bool
    {
        if (! $entity || $entity->registration_type !== 'company') {
            return false;
        }

        return $this->canForEntity($entity, 'company.users.view')
            || $this->canManageCompanyEmployees($entity);
    }

    public function canManageCompanyEmployees(?Entity $entity): bool
    {
        if (! $entity || $entity->registration_type !== 'company') {
            return false;
        }

        return $this->canForEntity($entity, 'company.users.manage')
            || $this->isPrimaryActiveMemberOf($entity);
    }

    public function localizedStatus(): string
    {
        return __('app.statuses.'.Str::lower($this->status ?: 'active'));
    }

    public function localizedRegistrationType(): string
    {
        if (! filled($this->registration_type)) {
            return __('app.dashboard.not_available');
        }

        return __('app.registration_types.'.Str::lower($this->registration_type));
    }

    public function isOperationallyActive(): bool
    {
        return ($this->status ?: 'active') === 'active';
    }

    public function usesRegistrationWorkflow(): bool
    {
        return in_array($this->registration_type, ['student', 'company', 'ngo', 'school'], true);
    }

    public function isImmutableRegistrationIdentityField(string $field): bool
    {
        return $this->usesRegistrationWorkflow()
            && $field === 'national_id';
    }

    public function canChangeStatusOutsideRegistrationReview(string $newStatus): bool
    {
        if (! $this->usesRegistrationWorkflow()) {
            return true;
        }

        return in_array($this->status, ['active', 'inactive'], true)
            && in_array($newStatus, ['active', 'inactive'], true);
    }

    public function requiresAdminApprovalBeforeLogin(): bool
    {
        return in_array($this->registration_type, ['student', 'ngo', 'school'], true);
    }

    public function canSignIn(): bool
    {
        if ($this->requiresPasswordSetup()) {
            return false;
        }

        if ($this->requiresAdminApprovalBeforeLogin()) {
            return ($this->status ?: 'active') === 'active';
        }

        return in_array($this->status ?: 'active', [
            'active',
            'pending_review',
            'needs_completion',
            'rejected',
        ], true);
    }

    public function requiresPasswordSetup(): bool
    {
        return (bool) $this->must_change_password;
    }
}

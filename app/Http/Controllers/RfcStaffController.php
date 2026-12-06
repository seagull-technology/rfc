<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Models\User;
use App\Services\RoleAssignmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RfcStaffController extends Controller
{
    private function entity(Request $request): Entity
    {
        $actor = $request->user();
        abort_unless($request->attributes->get('rfc_support') === true
            || ($actor->isOperationallyActive() && $actor->primaryEntity()?->group?->code === 'admins'
                && $actor->can('users.manage')), 403);

        return Entity::where('code', 'rfc-jordan')->where('status', 'active')
            ->whereHas('group', fn ($q) => $q->where('code', 'rfc'))->sole();
    }

    // Fail closed if these roles are later given additional permissions.
    private function roles(Entity $entity): array
    {
        return $entity->group->roles()->whereNull('entity_id')->where('guard_name', 'web')
            ->whereIn('name', ['rfc_intake_officer', 'rfc_reviewer'])
            ->whereDoesntHave('permissions', fn ($q) => $q->whereNotIn('name', [
                'access.admin-panel', 'applications.view.all', 'applications.review',
                'applications.request-clarification', 'applications.assign',
                'documents.view.all', 'workflow.view', 'permits.view.all',
            ]))->pluck('name', 'roles.id')->all();
    }

    private function members(Entity $entity, array $roles): Builder
    {
        // Count raw pivots, including inactive memberships and soft-deleted entities.
        $assigned = DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass());

        return User::query()->where('registration_type', 'staff')->whereIn('status', ['active', 'inactive'])
            ->whereKeyNot(auth()->id())
            ->whereIn('id', DB::table('entity_user')->select('user_id')->where('entity_id', $entity->id)->where('status', 'active'))
            ->whereNotIn('id', DB::table('entity_user')->select('user_id')->where('entity_id', '!=', $entity->id))
            ->whereIn('id', (clone $assigned)->select('model_id')->where('entity_id', $entity->id)->whereIn('role_id', array_keys($roles)))
            ->whereNotIn('id', (clone $assigned)->select('model_id')->groupBy('model_id')->havingRaw('COUNT(*) > 1'))
            ->whereNotIn('id', DB::table('model_has_permissions')->select('model_id')->where('model_type', (new User)->getMorphClass()))
            ->addSelect(['staff_role_id' => (clone $assigned)->select('role_id')->whereColumn('model_id', 'users.id')->limit(1)]);
    }

    public function index(Request $request): View
    {
        $entity = $this->entity($request);
        $roles = $this->roles($entity);
        $members = $this->members($entity, $roles)->orderBy('name')->paginate(25);

        return view('staff.index', compact('members', 'roles'));
    }

    public function form(Request $request, ?string $member = null): View
    {
        $entity = $this->entity($request);
        $roles = $this->roles($entity);
        $record = $member === null ? null : $this->members($entity, $roles)->findOrFail($member);

        return view('staff.member', compact('record', 'roles'));
    }

    public function save(Request $request, ?string $member = null): RedirectResponse
    {
        $entity = $this->entity($request);
        $roles = $this->roles($entity);
        $fields = [
            'name' => ['required', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'role' => ['required', 'string', Rule::in(array_values($roles))],
        ];
        $fields += $member === null ? [
            'username' => ['required', 'regex:/^[A-Za-z][A-Za-z0-9_.-]{2,63}$/D', 'unique:users,username'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'national_id' => ['required', 'digits:10', 'unique:users,national_id'],
            'phone' => ['required', 'regex:/^9627[0-9]{8}$/D', 'unique:users,phone'],
        ] : ['status' => ['required', Rule::in(['active', 'inactive'])]];
        abort_if(array_diff(array_keys($request->except('_token')), array_keys($fields)) !== [], 403);
        $data = $request->validate($fields);
        $user = DB::transaction(function () use ($member, $data, $roles, $entity, $request) {
            $service = app(RoleAssignmentService::class);
            $old = null;
            if ($member === null) {
                // The employee sets their own password via the existing SMS reset flow.
                $user = User::create([
                    ...array_intersect_key($data, array_flip(['name', 'username', 'email', 'national_id', 'phone'])),
                    'status' => 'active', 'registration_type' => 'staff', 'password' => Str::random(64),
                ]);
                $user->entities()->attach($entity->id, ['status' => 'active', 'is_primary' => true,
                    'joined_at' => now(), 'job_title' => $data['job_title'] ?? null]);
            } else {
                $user = $this->members($entity, $roles)->lockForUpdate()->findOrFail($member);
                $old = $roles[$user->staff_role_id];
                $user->update(['name' => $data['name'], 'status' => $data['status']]);
                $user->entities()->updateExistingPivot($entity->id, ['job_title' => $data['job_title'] ?? null]);
                if ($data['status'] === 'inactive' || $old !== $data['role']) {
                    $user->forceFill(['remember_token' => Str::random(60)])->save();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                    DB::table('login_otps')->where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
                }
            }
            if ($old !== $data['role']) {
                $audit = ['entity_id' => $entity->id, 'changed_by_user_id' => $request->user()->id];
                if ($old) {
                    $service->removeFromEntity($user, $entity, $old);
                    $user->roleAssignmentAudits()->create($audit + ['role_name' => $old, 'action' => 'removed']);
                }
                $service->assignToEntity($user, $entity, $data['role']);
                $user->roleAssignmentAudits()->create($audit + ['role_name' => $data['role'], 'action' => 'added']);
            }

            return $user;
        });
        Log::notice('RFC staff account saved', ['actor' => $request->user()->id, 'user' => $user->id, 'status' => $user->status]);

        return redirect()->route('rfc.staff.index')->with('status',__('staff.saved'));
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application as FilmApplication;
use App\Models\ApplicationAuthorityApproval;
use App\Models\ApprovalRoutingRule;
use App\Models\ApprovalRoutingRuleAudit;
use App\Models\Entity;
use App\Models\Group;
use App\Models\ScoutingRequest;
use App\Models\User;
use App\Models\UserRoleAssignmentAudit;
use App\Notifications\ProfileChangeInboxNotification;
use App\Notifications\RegistrationApprovedNotification;
use App\Notifications\RegistrationCompletionRequestedNotification;
use App\Services\AuthorityApprovalNotificationService;
use App\Services\RoleAssignmentService;
use App\Support\ApplicationWorkflowRegistry;
use App\Support\EntityLogo;
use App\Support\ProfileChangeRequests;
use App\Support\UploadedFileStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EntityManagementController extends Controller
{
    public function __construct(
        private readonly RoleAssignmentService $roleAssignmentService,
        private readonly AuthorityApprovalNotificationService $authorityApprovalNotificationService,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['all', 'active', 'inactive', 'pending_review', 'needs_completion', 'rejected'])],
            'registration_type' => ['nullable', Rule::in(['all', 'student', 'company', 'ngo', 'school', 'staff'])],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'deleted' => ['nullable', Rule::in(['all', 'without', 'only'])],
        ]);

        $baseQuery = Entity::query()
            ->withTrashed()
            ->with(['group', 'users']);

        if (filled($filters['q'] ?? null)) {
            $search = trim((string) $filters['q']);
            $baseQuery->where(function (Builder $builder) use ($search): void {
                $builder
                    ->where('name_en', 'like', '%'.$search.'%')
                    ->orWhere('name_ar', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('registration_no', 'like', '%'.$search.'%')
                    ->orWhere('code', 'like', '%'.$search.'%')
                    ->orWhere('national_id', 'like', '%'.$search.'%');
            });
        }

        if (($filters['status'] ?? 'all') !== 'all') {
            $baseQuery->where('status', $filters['status']);
        }

        if (($filters['registration_type'] ?? 'all') !== 'all') {
            $baseQuery->where('registration_type', $filters['registration_type']);
        }

        if (filled($filters['group_id'] ?? null)) {
            $baseQuery->where('group_id', $filters['group_id']);
        }

        match ($filters['deleted'] ?? 'all') {
            'without' => $baseQuery->whereNull('deleted_at'),
            'only' => $baseQuery->onlyTrashed(),
            default => null,
        };

        return view('admin.entities.index', [
            'entities' => (clone $baseQuery)
                ->withCount('users')
                ->orderByRaw("case when status = 'pending_review' then 0 when status = 'needs_completion' then 1 else 2 end")
                ->orderBy('name_en')
                ->get(),
            'reviewQueue' => Entity::query()
                ->with(['group', 'users'])
                ->whereNull('deleted_at')
                ->where('status', 'pending_review')
                ->orderByDesc('updated_at')
                ->get(),
            'groups' => Group::query()
                ->orderBy('id')
                ->get(),
            'filters' => [
                'q' => $filters['q'] ?? '',
                'status' => $filters['status'] ?? 'all',
                'registration_type' => $filters['registration_type'] ?? 'all',
                'group_id' => isset($filters['group_id']) ? (string) $filters['group_id'] : '',
                'deleted' => $filters['deleted'] ?? 'all',
            ],
        ]);
    }

    public function create(): View
    {
        return view('admin.entities.create', [
            'groups' => Group::query()
                ->with('roles')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'group_id' => ['required', 'exists:groups,id'],
            'code' => ['nullable', 'string', 'max:255', 'unique:entities,code'],
            'name_en' => ['required', 'string', 'max:255'],
            'name_ar' => ['required', 'string', 'max:255'],
            'registration_no' => ['nullable', 'string', 'max:255', 'unique:entities,registration_no'],
            'national_id' => ['nullable', 'string', 'max:255', 'unique:entities,national_id'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        Entity::query()->create($validated);

        return redirect()
            ->route('admin.entities.index')
            ->with('status', __('app.admin.entities.created'));
    }

    public function show(string $entity): View
    {
        $entity = $this->findEntity($entity);
        $entity->load(['group', 'users']);
        $primaryOwner = $entity->users
            ->sortByDesc(fn (User $user): int => (int) ($user->pivot?->is_primary ?? false))
            ->first();
        $reviewedByUserId = data_get($entity->metadata, 'review.reviewed_by_user_id');
        $reviewHistory = collect((array) data_get($entity->metadata, 'review_history', []))
            ->sortByDesc('reviewed_at')
            ->values();
        $reviewerNames = User::query()
            ->withTrashed()
            ->whereIn('id', $reviewHistory->pluck('reviewed_by_user_id')->filter()->unique()->all())
            ->get()
            ->mapWithKeys(fn (User $user): array => [$user->getKey() => $user->displayName()]);
        $applications = FilmApplication::query()
            ->with(['authorityApprovals', 'submittedBy'])
            ->where('entity_id', $entity->getKey())
            ->newestFirst()
            ->get();
        $monthlyApplications = collect(range(5, 0))
            ->map(fn (int $offset) => now()->copy()->startOfMonth()->subMonths($offset))
            ->map(function ($month) use ($applications): array {
                $count = $applications->filter(
                    fn (FilmApplication $application): bool => optional($application->created_at)->format('Y-m') === $month->format('Y-m')
                )->count();

                return [
                    'label' => $month->translatedFormat('M'),
                    'count' => $count,
                ];
            })
            ->values();
        $applicationsByCategory = $applications
            ->filter(fn (FilmApplication $application): bool => filled($application->work_category))
            ->groupBy(fn (FilmApplication $application): string => (string) $application->work_category)
            ->map(fn ($group) => $group->count())
            ->sortDesc();
        $budgetByProject = $applications
            ->filter(fn (FilmApplication $application): bool => filled($application->estimated_budget))
            ->take(6)
            ->map(fn (FilmApplication $application): array => [
                'label' => $application->project_name,
                'value' => (float) $application->estimated_budget,
            ])
            ->values();
        $crewByProject = $applications
            ->filter(fn (FilmApplication $application): bool => filled($application->estimated_crew_count))
            ->take(6)
            ->map(fn (FilmApplication $application): array => [
                'label' => $application->project_name,
                'value' => (int) $application->estimated_crew_count,
            ])
            ->values();
        $approvalDurationByAuthority = ApplicationAuthorityApproval::query()
            ->whereHas('application', fn (Builder $query): Builder => $query->where('entity_id', $entity->getKey()))
            ->with('application')
            ->whereNotNull('decided_at')
            ->latest('decided_at')
            ->get()
            ->groupBy('authority_code')
            ->map(function ($approvals, string $authorityCode): ?array {
                $durations = $approvals
                    ->map(function (ApplicationAuthorityApproval $approval): ?float {
                        $startedAt = $approval->application?->submitted_at ?? $approval->application?->created_at;

                        if (! $startedAt || ! $approval->decided_at) {
                            return null;
                        }

                        return round($startedAt->diffInHours($approval->decided_at), 1);
                    })
                    ->filter(fn (?float $value): bool => $value !== null);

                if ($durations->isEmpty()) {
                    return null;
                }

                return [
                    'code' => $authorityCode,
                    'average_hours' => round($durations->avg(), 1),
                ];
            })
            ->filter()
            ->sortByDesc('average_hours')
            ->take(6)
            ->values();
        $resolvedApplications = $applications->whereIn('status', ['approved', 'rejected'])->count();
        $approvedApplications = $applications->where('status', 'approved')->count();
        $scoutingRequestsCount = ScoutingRequest::query()
            ->where('entity_id', $entity->getKey())
            ->count();
        $approvalAverage = $applications->count() > 0
            ? round(($approvedApplications / $applications->count()) * 100)
            : 0;
        $isAuthorityEntity = $entity->group?->code === 'authorities';
        $authorityRoutingRules = collect();
        $recentAuthorityApprovals = collect();
        $authorityDelegationCodes = [];
        $authorityDelegationMembers = collect();
        $authorityDelegationMap = [];
        $authorityOperations = [
            'routing_rules_total' => 0,
            'routing_rules_active' => 0,
            'approvals_total' => 0,
            'approvals_pending' => 0,
            'average_hours' => null,
        ];

        if ($isAuthorityEntity) {
            $authorityRoutingRules = ApprovalRoutingRule::query()
                ->with(['latestAudit.changedBy'])
                ->withCount('authorityApprovals')
                ->withMax('authorityApprovals', 'updated_at')
                ->where('request_type', 'application')
                ->where('target_entity_id', $entity->getKey())
                ->orderByDesc('is_active')
                ->orderBy('priority')
                ->orderBy('id')
                ->get();

            $recentAuthorityApprovals = ApplicationAuthorityApproval::query()
                ->with(['application.entity', 'assignedTo', 'reviewedBy', 'routingRule'])
                ->where('entity_id', $entity->getKey())
                ->latest('updated_at')
                ->take(8)
                ->get();
            $authorityDelegationCodes = ApplicationWorkflowRegistry::approvalCodesForEntity($entity);
            $authorityDelegationMembers = $entity->activeMembers()->values();
            $authorityDelegationMap = $entity->authorityDelegationMap();

            $resolvedAuthorityApprovals = ApplicationAuthorityApproval::query()
                ->with('application')
                ->where('entity_id', $entity->getKey())
                ->whereNotNull('decided_at')
                ->get();

            $averageAuthorityResponseHours = $resolvedAuthorityApprovals
                ->map(function (ApplicationAuthorityApproval $approval): ?float {
                    $startedAt = $approval->application?->submitted_at ?? $approval->application?->created_at;

                    if (! $startedAt || ! $approval->decided_at) {
                        return null;
                    }

                    return round($startedAt->diffInHours($approval->decided_at), 1);
                })
                ->filter(fn (?float $hours): bool => $hours !== null);

            $authorityOperations = [
                'routing_rules_total' => $authorityRoutingRules->count(),
                'routing_rules_active' => $authorityRoutingRules->where('is_active', true)->count(),
                'approvals_total' => ApplicationAuthorityApproval::query()
                    ->where('entity_id', $entity->getKey())
                    ->count(),
                'approvals_pending' => ApplicationAuthorityApproval::query()
                    ->where('entity_id', $entity->getKey())
                    ->whereIn('status', ['pending', 'in_review'])
                    ->count(),
                'average_hours' => $averageAuthorityResponseHours->isNotEmpty()
                    ? round($averageAuthorityResponseHours->avg(), 1)
                    : null,
            ];
        }

        return view('admin.entities.show', [
            'entity' => $entity,
            'isAuthorityEntity' => $isAuthorityEntity,
            'reviewData' => (array) data_get($entity->metadata, 'review', []),
            'reviewHistory' => $reviewHistory,
            'reviewerNames' => $reviewerNames,
            'primaryOwner' => $primaryOwner,
            'profileOfficialFields' => ProfileChangeRequests::officialFields($entity),
            'profileChangeRequests' => ProfileChangeRequests::all($entity),
            'pendingProfileChangeRequest' => ProfileChangeRequests::pending($entity),
            'reviewedByUser' => $reviewedByUserId ? User::query()->withTrashed()->find($reviewedByUserId) : null,
            'groups' => Group::query()->orderBy('id')->get(),
            'users' => User::query()->orderBy('name')->get(),
            'allowedRoles' => $this->roleAssignmentService->allowedRolesForEntity($entity),
            'members' => $entity->users
                ->sortBy('name')
                ->map(fn (User $user): array => [
                    'user' => $user,
                    'roles' => $user->roleNamesForEntity($entity),
                ]),
            'roleAssignmentAudits' => UserRoleAssignmentAudit::query()
                ->with(['user', 'changedBy'])
                ->where('entity_id', $entity->getKey())
                ->latest()
                ->take(20)
                ->get(),
            'authorityRoutingRules' => $authorityRoutingRules,
            'recentAuthorityApprovals' => $recentAuthorityApprovals,
            'authorityDelegationCodes' => $authorityDelegationCodes,
            'authorityDelegationMembers' => $authorityDelegationMembers,
            'authorityDelegationMap' => $authorityDelegationMap,
            'authorityOperations' => $authorityOperations,
            'entityApplications' => $applications,
            'entityAnalytics' => [
                'stats' => [
                    'production_requests' => $applications->count(),
                    'scouting_requests' => $scoutingRequestsCount,
                    'previous_projects' => $resolvedApplications,
                    'approval_average' => $approvalAverage,
                ],
                'charts' => [
                    'applications_by_type' => $applicationsByCategory,
                    'budget_by_project' => $budgetByProject,
                    'applications_by_month' => $monthlyApplications,
                    'crew_by_project' => $crewByProject,
                    'authority_response_average' => $approvalDurationByAuthority,
                ],
            ],
        ]);
    }

    public function update(Request $request, string $entity): RedirectResponse
    {
        $record = $this->findEntity($entity);

        $validated = $request->validate([
            'group_id' => ['required', 'exists:groups,id'],
            'code' => ['nullable', 'string', 'max:255', Rule::unique('entities', 'code')->ignore($record->getKey())],
            'name_en' => ['required', 'string', 'max:255'],
            'name_ar' => ['required', 'string', 'max:255'],
            'registration_no' => ['nullable', 'string', 'max:255', Rule::unique('entities', 'registration_no')->ignore($record->getKey())],
            'national_id' => ['nullable', 'string', 'max:255', Rule::unique('entities', 'national_id')->ignore($record->getKey())],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive', 'pending_review', 'needs_completion', 'rejected'])],
            'address' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);

        DB::transaction(function () use ($record, $validated): void {
            $record = Entity::query()->withTrashed()->lockForUpdate()->findOrFail($record->getKey());

            $this->ensureGovernmentIdentityUnchanged($record, $validated);

            if ($record->usesRegistrationWorkflow() && $validated['status'] !== $record->status) {
                throw ValidationException::withMessages([
                    'status' => __('app.admin.entities.registration_status_requires_review'),
                ]);
            }

            $metadata = $record->metadata ?? [];
            $metadata['address'] = $validated['address'] ?: null;
            $metadata['description'] = $validated['description'] ?: null;

            $record->forceFill([
                'group_id' => $validated['group_id'],
                'code' => $validated['code'] ?: null,
                'name_en' => $validated['name_en'],
                'name_ar' => $validated['name_ar'],
                'registration_no' => $record->isImmutableRegistrationIdentityField('registration_no')
                    ? $record->registration_no
                    : ($validated['registration_no'] ?: null),
                'national_id' => $record->isImmutableRegistrationIdentityField('national_id')
                    ? $record->national_id
                    : ($validated['national_id'] ?: null),
                'email' => $validated['email'] ?: null,
                'phone' => $validated['phone'] ?: null,
                'status' => $validated['status'],
                'metadata' => $metadata,
            ])->save();
        });

        return redirect()
            ->route('admin.entities.show', $record->getKey())
            ->with('status', __('app.admin.entities.updated'));
    }

    public function updateStatus(Request $request, string $entity): RedirectResponse
    {
        $record = $this->findEntity($entity);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive', 'pending_review', 'needs_completion', 'rejected'])],
        ]);

        DB::transaction(function () use ($record, $validated): void {
            $record = Entity::query()->withTrashed()->lockForUpdate()->findOrFail($record->getKey());

            if (! $record->canChangeStatusOutsideRegistrationReview($validated['status'])) {
                throw ValidationException::withMessages([
                    'status' => __('app.admin.entities.registration_status_requires_review'),
                ]);
            }

            $record->forceFill([
                'status' => $validated['status'],
            ])->save();

            foreach ($record->users()->lockForUpdate()->get() as $user) {
                $user->forceFill([
                    'status' => $validated['status'],
                ])->save();
            }
        });

        return back()->with('status', __('app.admin.entities.status_updated'));
    }

    public function downloadRegistrationDocument(string $entity): StreamedResponse|RedirectResponse
    {
        $entity = $this->findEntity($entity);
        $path = data_get($entity->metadata, 'registration_document_path');

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return redirect()
                ->route('admin.entities.show', $entity)
                ->withErrors([
                    'entity' => __('app.admin.entities.registration_document_missing'),
                ]);
        }

        return Storage::disk('local')->download(
            $path,
            data_get($entity->metadata, 'registration_document_name', basename($path)),
        );
    }

    public function registrationLogo(string $entity): StreamedResponse|RedirectResponse
    {
        $entity = $this->findEntity($entity);
        $path = data_get($entity->metadata, 'logo_path');

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return redirect()
                ->route('admin.entities.show', $entity)
                ->withErrors([
                    'entity' => __('app.admin.entities.registration_logo_missing'),
                ]);
        }

        return Storage::disk('local')->response(
            $path,
            data_get($entity->metadata, 'logo_name', basename($path)),
            ['Content-Type' => data_get($entity->metadata, 'logo_mime', 'image/png')],
        );
    }

    public function updateRegistrationLogo(Request $request, string $entity): RedirectResponse
    {
        $validated = $request->validate([
            'picture_action' => ['required', Rule::in(['replace', 'remove'])],
            'logo_version' => ['required', 'string', 'size:12'],
            'logo' => ['required_if:picture_action,replace', 'prohibited_if:picture_action,remove', ...EntityLogo::validationRules()],
        ], EntityLogo::validationMessages());

        $remove = $validated['picture_action'] === 'remove';
        $newPath = null;

        try {
            $record = DB::transaction(function () use ($request, $entity, $validated, $remove, &$newPath): Entity {
                $record = Entity::query()->lockForUpdate()->findOrFail($entity);
                abort_unless(EntityLogo::canManage($request->user(), $record), 403);

                $metadata = $record->metadata ?? [];
                $oldPath = $metadata['logo_path'] ?? null;
                if ($validated['logo_version'] !== EntityLogo::version($record) || ($remove && blank($oldPath))) {
                    throw ValidationException::withMessages(['logo' => __('app.admin.entities.picture_changed')]);
                }

                if ($remove) {
                    unset($metadata['logo_path'], $metadata['logo_name'], $metadata['logo_mime'], $metadata['logo_size']);
                } else {
                    $logo = $validated['logo'];
                    $newPath = rescue(fn () => UploadedFileStorage::store($logo, 'registration-logos/'.$record->registration_type));
                    if (! $newPath) {
                        throw ValidationException::withMessages(['logo' => __('app.admin.entities.picture_save_failed')]);
                    }

                    $metadata['logo_path'] = $newPath;
                    $metadata['logo_name'] = $logo->getClientOriginalName();
                    $metadata['logo_mime'] = $logo->getMimeType();
                    $metadata['logo_size'] = $logo->getSize();
                }

                $record->metadata = $metadata;
                if (! $record->save()) {
                    throw ValidationException::withMessages(['logo' => __('app.admin.entities.picture_save_failed')]);
                }

                DB::afterCommit(fn () => rescue(fn () => EntityLogo::discardIfUnused($oldPath, $record->registration_type)));

                return $record;
            });
        } catch (\Throwable $exception) {
            if ($newPath) {
                rescue(fn () => Storage::disk('local')->delete($newPath));
            }

            throw $exception;
        }

        Log::info('Applicant profile picture updated', [
            'actor_id' => $request->user()->getKey(),
            'entity_id' => $record->getKey(),
            'action' => $validated['picture_action'],
        ]);

        return redirect()->route('admin.entities.show', $record)
            ->with('status', $remove ? __('app.admin.entities.picture_removed') : __('app.admin.entities.picture_updated'));
    }

    public function review(Request $request, string $entity): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'needs_completion'])],
            'note' => ['nullable', 'string', 'max:2000'],
            'review_version' => ['sometimes', 'string', 'size:64'],
        ]);

        $status = match ($validated['decision']) {
            'approve' => 'active',
            'reject' => 'rejected',
            default => 'needs_completion',
        };

        $entity = DB::transaction(function () use ($entity, $request, $validated, $status): Entity {
            $record = Entity::query()
                ->withTrashed()
                ->lockForUpdate()
                ->findOrFail($entity);

            if (! $record->isRegistrationReviewable() || (isset($validated['review_version'])
                && ! hash_equals($record->registrationReviewVersion(), $validated['review_version']))) {
                throw ValidationException::withMessages([
                    'decision' => __('app.admin.entities.registration_review_already_resolved'),
                ]);
            }

            if ($validated['decision'] !== 'approve') {
                $this->requireApplicantNote($validated['note'] ?? null, rejectPlaceholder: true);
            }

            $metadata = $record->metadata ?? [];
            $checkName = $validated['decision'] === 'approve' && ($metadata['company_name_source'] ?? null) === 'applicant';
            if ($checkName && ! $request->boolean('company_name_checked')) {
                throw ValidationException::withMessages(['company_name_checked' => __('app.auth.company_name_check')]);
            }

            $reviewEntry = array_filter([
                'decision' => $validated['decision'],
                'company_name_checked' => $checkName ? true : null,
                'note' => $validated['note'] ?? null,
                'reviewed_at' => now()->toDateTimeString(),
                'reviewed_by_user_id' => $request->user()?->getKey(),
            ], static fn ($value) => $value !== null && $value !== '');
            $record->forceFill([
                'status' => $status,
                'metadata' => $this->appendReview($metadata, $reviewEntry),
            ])->save();

            foreach ($record->users()->lockForUpdate()->get() as $user) {
                $user->forceFill([
                    'status' => $status,
                ])->save();
            }

            $record = $record->fresh(['group', 'users']);
            $primaryOwner = $record->users
                ->sortByDesc(fn (User $user): int => (int) ($user->pivot?->is_primary ?? false))
                ->first();

            // Persist the inbox and external delivery jobs with the decision. A queue
            // insert failure rolls back; provider failures are retried by the worker.
            if ($primaryOwner) {
                $primaryOwner->notify($validated['decision'] === 'approve'
                    ? new RegistrationApprovedNotification(entity: $record, note: $validated['note'] ?? null)
                    : new RegistrationCompletionRequestedNotification(
                        entity: $record,
                        decision: $validated['decision'],
                        note: $validated['note'] ?? null,
                    ));
            }

            return $record;
        });

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.entities.review_saved'));
    }

    public function updateCompletionNote(Request $request, string $entity): RedirectResponse
    {
        $input = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'review_version' => ['required', 'string', 'size:64'],
            'decision' => ['prohibited'],
            'status' => ['prohibited'],
        ], ['note.required' => __('app.admin.entities.note_required')]);
        $this->requireApplicantNote($input['note']);

        DB::transaction(function () use ($entity, $request, $input): void {
            $record = Entity::query()->lockForUpdate()->findOrFail($entity);
            if (! $record->canUpdateCompletionNote()
                || ! hash_equals($record->registrationReviewVersion(), $input['review_version'])) {
                throw ValidationException::withMessages(['review_version' => __('app.admin.entities.stale_completion')]);
            }

            $owners = $record->users()->wherePivot('is_primary', true)->wherePivot('status', 'active')
                ->lockForUpdate()->get();
            if ($owners->count() !== 1) {
                throw ValidationException::withMessages(['note' => __('app.admin.entities.missing_owner')]);
            }

            $entry = [
                'decision' => 'needs_completion',
                'event' => 'completion_reminder',
                'note' => $input['note'],
                'reviewed_at' => now()->toDateTimeString(),
                'reviewed_by_user_id' => $request->user()->getKey(),
            ];
            $record->forceFill(['metadata' => $this->appendReview($record->metadata ?? [], $entry)])->save();
            $owners->first()->notify(new RegistrationCompletionRequestedNotification(
                entity: $record, decision: 'needs_completion', note: $input['note'],
            ));
        });

        return redirect()->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.entities.completion_queued'));
    }

    private function requireApplicantNote(?string $note, bool $rejectPlaceholder = false): void
    {
        // Reject empty text and hidden placeholders from pre-deployment queue forms.
        if (! preg_match('/[^\s\p{Cf}]/u', $note ?? '') || ($rejectPlaceholder && in_array(trim($note), [
            __('app.admin.entities.default_completion_note'), __('app.admin.entities.default_rejection_note'),
        ], true))) {
            throw ValidationException::withMessages(['note' => __('app.admin.entities.note_required')]);
        }
    }

    private function appendReview(array $metadata, array $entry): array
    {
        $history = array_values((array) ($metadata['review_history'] ?? []));
        if (! $history && ! empty($metadata['review'])) {
            $history[] = $metadata['review'];
        }
        $history[] = $entry;
        $metadata['review_history'] = $history;
        $metadata['review'] = $entry;

        return $metadata;
    }

    public function reviewProfileChangeRequest(Request $request, string $entity, string $requestKey): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $entity = DB::transaction(function () use ($request, $entity, $validated, $requestKey): Entity {
            $entity = Entity::query()->lockForUpdate()->findOrFail($entity);
            $metadata = $entity->metadata ?? [];
            $requests = collect((array) ($metadata['profile_change_requests'] ?? []))->values();
            $requestIndex = $requests->search(fn (array $item): bool => ($item['id'] ?? null) === $requestKey);

            if ($requestIndex === false || data_get($requests[$requestIndex], 'status') !== 'pending') {
                throw ValidationException::withMessages([
                    'profile_change_request' => __('app.admin.entities.profile_change_missing'),
                ]);
            }

            $changeRequest = $requests[$requestIndex];
            $fields = (array) ($changeRequest['fields'] ?? []);
            $appliedFields = $fields;
            $ignoredLockedFields = [];

            if ($validated['decision'] === 'approve') {
                $appliedFields = collect($fields)
                    ->reject(fn (mixed $change, string $field): bool => $entity->isImmutableRegistrationIdentityField($field))
                    ->all();
                $ignoredLockedFields = array_keys(array_diff_key($fields, $appliedFields));
                [$columns, $metadataUpdates] = ProfileChangeRequests::splitApprovedPayload($appliedFields);

                $this->ensureOfficialChangeUniqueness($entity, $columns);

                foreach ($metadataUpdates as $field => $value) {
                    $metadata[$field] = $value;
                }

                $entity->forceFill($columns);
            }

            $updatedRequest = [
                ...$changeRequest,
                'fields' => $appliedFields,
                'ignored_locked_fields' => $ignoredLockedFields,
                'status' => $validated['decision'] === 'approve' ? 'approved' : 'rejected',
                'reviewed_at' => now()->toDateTimeString(),
                'reviewed_by_user_id' => $request->user()?->getKey(),
                'reviewed_by_name' => $request->user()?->displayName(),
                'review_note' => $validated['note'] ?? null,
            ];

            $requests[$requestIndex] = $updatedRequest;
            $metadata['profile_change_requests'] = $requests->values()->all();

            $entity->forceFill(['metadata' => $metadata])->save();

            $primaryOwner = $entity->users()
                ->orderByDesc('entity_user.is_primary')
                ->orderBy('users.name')
                ->first();

            if ($primaryOwner) {
                $primaryOwner->notify(new ProfileChangeInboxNotification(
                    typeKey: $validated['decision'] === 'approve' ? 'profile_change_approved' : 'profile_change_rejected',
                    title: $validated['decision'] === 'approve'
                        ? __('app.profile.notifications.change_approved_title')
                        : __('app.profile.notifications.change_rejected_title'),
                    body: $validated['decision'] === 'approve'
                        ? __('app.profile.notifications.change_approved_body', ['entity' => $entity->displayName()])
                        : __('app.profile.notifications.change_rejected_body', ['entity' => $entity->displayName()]),
                    routeName: 'profile.show',
                    entityId: $entity->getKey(),
                    requestKey: $requestKey,
                ));
            }

            return $entity;
        });

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.entities.profile_change_review_saved'));
    }

    public function destroy(string $entity): RedirectResponse
    {
        $record = $this->findEntity($entity);

        if (! $record->trashed()) {
            $record->forceFill(['status' => 'inactive'])->save();
            $record->delete();
        }

        return redirect()
            ->route('admin.entities.index')
            ->with('status', __('app.admin.entities.deleted'));
    }

    public function restore(string $entity): RedirectResponse
    {
        $record = $this->findEntity($entity);

        if ($record->trashed()) {
            $record->restore();
            $record->forceFill([
                'status' => $record->status === 'inactive' ? 'active' : $record->status,
            ])->save();
        }

        return redirect()
            ->route('admin.entities.show', $record->getKey())
            ->with('status', __('app.admin.entities.restored'));
    }

    public function storeMember(Request $request, string $entity): RedirectResponse
    {
        $entity = $this->findEntity($entity);
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['nullable', 'string'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'is_primary' => ['nullable', 'boolean'],
        ]);

        $user = User::query()->findOrFail($validated['user_id']);
        $roles = $this->validatedRolesForEntity($entity, $validated['roles'] ?? []);
        $isPrimary = (bool) ($validated['is_primary'] ?? false);

        DB::transaction(function () use ($request, $entity, $user, $validated, $roles, $isPrimary): void {
            if ($isPrimary) {
                DB::table('entity_user')
                    ->where('user_id', $user->getKey())
                    ->update(['is_primary' => false]);
            }

            $pivotAttributes = [
                'job_title' => $validated['job_title'] ?? null,
                'is_primary' => $isPrimary,
                'status' => 'active',
            ];

            if ($entity->users()->whereKey($user->getKey())->exists()) {
                $entity->users()->updateExistingPivot($user->getKey(), $pivotAttributes);
            } else {
                $entity->users()->attach($user->getKey(), [
                    ...$pivotAttributes,
                    'joined_at' => now(),
                ]);
            }

            foreach ($roles as $roleName) {
                $hadRole = $this->userHasEntityRole($user, $entity, $roleName);
                $this->roleAssignmentService->assignToEntity($user, $entity, $roleName);

                if (! $hadRole) {
                    $this->logRoleAssignmentAudit(
                        user: $user,
                        entity: $entity,
                        roleName: $roleName,
                        action: 'added',
                        changedByUserId: $request->user()?->getKey(),
                    );
                }
            }
        });

        $this->authorityApprovalNotificationService->notifyUserAboutOpenApprovals(
            $user->refresh(),
            $entity,
            $request->user()?->getKey(),
        );

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.entities.member_added'));
    }

    public function destroyMemberRole(string $entity, string $user, string $role): RedirectResponse
    {
        $entityRecord = $this->findEntity($entity);
        $userRecord = User::query()->withTrashed()->with(['entities.group'])->findOrFail($user);

        abort_unless($userRecord->entities()->whereKey($entityRecord->getKey())->exists(), 404);

        $hadRole = $this->userHasEntityRole($userRecord, $entityRecord, $role);
        $this->roleAssignmentService->removeFromEntity($userRecord, $entityRecord, $role);

        if ($hadRole) {
            $this->logRoleAssignmentAudit(
                user: $userRecord,
                entity: $entityRecord,
                roleName: $role,
                action: 'removed',
                changedByUserId: request()->user()?->getKey(),
            );
        }

        return redirect()
            ->route('admin.entities.show', $entityRecord)
            ->with('status', __('app.admin.entities.role_removed'));
    }

    public function setPrimaryMember(string $entity, string $user): RedirectResponse
    {
        $entityRecord = $this->findEntity($entity);
        $userRecord = User::query()->withTrashed()->with(['entities.group'])->findOrFail($user);

        abort_unless($userRecord->entities()->whereKey($entityRecord->getKey())->exists(), 404);

        DB::transaction(function () use ($entityRecord, $userRecord): void {
            DB::table('entity_user')
                ->where('entity_id', $entityRecord->getKey())
                ->update(['is_primary' => false]);

            $entityRecord->users()->updateExistingPivot($userRecord->getKey(), [
                'is_primary' => true,
                'status' => 'active',
                'left_at' => null,
            ]);
        });

        return redirect()
            ->route('admin.entities.show', $entityRecord)
            ->with('status', __('app.admin.entities.primary_member_updated'));
    }

    public function updateMemberStatus(Request $request, string $entity, string $user): RedirectResponse
    {
        $entityRecord = $this->findEntity($entity);
        $userRecord = User::query()->withTrashed()->with(['entities.group'])->findOrFail($user);

        abort_unless($userRecord->entities()->whereKey($entityRecord->getKey())->exists(), 404);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $membership = $userRecord->entities()->whereKey($entityRecord->getKey())->firstOrFail()->pivot;
        $isPrimaryMembership = (bool) ($membership?->is_primary ?? false);
        $targetStatus = $validated['status'];

        DB::transaction(function () use ($entityRecord, $userRecord, $targetStatus, $isPrimaryMembership): void {
            $entityRecord->users()->updateExistingPivot($userRecord->getKey(), [
                'status' => $targetStatus,
                'left_at' => $targetStatus === 'inactive' ? now() : null,
                'is_primary' => $targetStatus === 'inactive' && $isPrimaryMembership ? false : $isPrimaryMembership,
            ]);
        });

        return redirect()
            ->route('admin.entities.show', $entityRecord)
            ->with('status', __('app.admin.entities.member_status_updated'));
    }

    public function destroyMember(string $entity, string $user): RedirectResponse
    {
        $entityRecord = $this->findEntity($entity);
        $userRecord = User::query()->withTrashed()->with(['entities.group'])->findOrFail($user);

        abort_unless($userRecord->entities()->whereKey($entityRecord->getKey())->exists(), 404);

        $roles = $userRecord->roleNamesForEntity($entityRecord);

        DB::transaction(function () use ($entityRecord, $userRecord, $roles): void {
            foreach ($roles as $roleName) {
                $this->roleAssignmentService->removeFromEntity($userRecord, $entityRecord, $roleName);

                $this->logRoleAssignmentAudit(
                    user: $userRecord,
                    entity: $entityRecord,
                    roleName: $roleName,
                    action: 'removed',
                    changedByUserId: request()->user()?->getKey(),
                );
            }

            $entityRecord->users()->detach($userRecord->getKey());
        });

        return redirect()
            ->route('admin.entities.show', $entityRecord)
            ->with('status', __('app.admin.entities.member_removed'));
    }

    public function updateAuthorityDelegation(Request $request, string $entity): RedirectResponse
    {
        $entity = $this->findAuthorityEntity($entity);
        $approvalCodes = ApplicationWorkflowRegistry::approvalCodesForEntity($entity);
        $validated = $request->validate([
            'approval_code' => ['required', Rule::in($approvalCodes)],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $assignedUserId = filled($validated['assigned_user_id'] ?? null)
            ? (int) $validated['assigned_user_id']
            : null;

        if ($assignedUserId !== null && ! $this->entityHasActiveMember($entity, $assignedUserId)) {
            throw ValidationException::withMessages([
                'assigned_user_id' => __('app.admin.entities.authority_delegation_invalid_member'),
            ]);
        }

        $metadata = $entity->metadata ?? [];
        $delegationMap = $entity->authorityDelegationMap();

        if ($assignedUserId === null) {
            unset($delegationMap[$validated['approval_code']]);
        } else {
            $delegationMap[$validated['approval_code']] = $assignedUserId;
        }

        data_set($metadata, 'authority_delegation.approval_user_map', $delegationMap);

        $entity->forceFill([
            'metadata' => $metadata,
        ])->save();

        ApplicationAuthorityApproval::query()
            ->where('entity_id', $entity->getKey())
            ->where('authority_code', $validated['approval_code'])
            ->where('status', 'pending')
            ->update([
                'assigned_user_id' => $assignedUserId,
                'assigned_at' => $assignedUserId ? now() : null,
            ]);

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', $assignedUserId !== null
                ? __('app.admin.entities.authority_delegation_saved')
                : __('app.admin.entities.authority_delegation_cleared'));
    }

    public function storeAuthorityRouting(Request $request, string $entity): RedirectResponse
    {
        $entity = $this->findAuthorityEntity($entity);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'approval_code' => ['required', Rule::in($this->approvalRoutingApprovalCodes())],
            'priority' => ['required', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $conditions = $this->emptyApprovalRoutingConditions();
        $isActive = (bool) ($validated['is_active'] ?? false);

        if ($isActive && $this->hasDuplicateBroadActiveRoutingRule($entity, $validated['approval_code'])) {
            return redirect()
                ->route('admin.entities.show', $entity)
                ->withErrors(['approval_code' => __('app.admin.approval_routing.duplicate_active_rule')])
                ->withInput();
        }

        $rule = ApprovalRoutingRule::query()->create([
            'name' => $validated['name'],
            'request_type' => 'application',
            'approval_code' => $validated['approval_code'],
            'target_entity_id' => $entity->getKey(),
            'conditions' => $conditions,
            'priority' => (int) $validated['priority'],
            'is_active' => $isActive,
        ]);

        $this->logApprovalRoutingAudit(
            action: 'created',
            rule: $rule,
            userId: $request->user()?->getKey(),
            oldValues: null,
            newValues: $this->approvalRoutingAuditValues($rule),
        );

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.approval_routing.created'));
    }

    public function updateAuthorityRoutingStatus(Request $request, string $entity, ApprovalRoutingRule $approvalRouting): RedirectResponse
    {
        $entity = $this->findAuthorityEntity($entity);
        $this->ensureRoutingRuleBelongsToEntity($approvalRouting, $entity);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        if ((bool) $validated['is_active'] && ! $approvalRouting->is_active && $this->hasDuplicateBroadActiveRoutingRule($entity, $approvalRouting->approval_code, $approvalRouting->getKey())) {
            return redirect()
                ->route('admin.entities.show', $entity)
                ->withErrors(['approval_code' => __('app.admin.approval_routing.duplicate_active_rule')]);
        }

        $oldValues = $this->approvalRoutingAuditValues($approvalRouting);

        $approvalRouting->forceFill([
            'is_active' => (bool) $validated['is_active'],
        ])->save();
        $approvalRouting->refresh();

        $this->logApprovalRoutingAudit(
            action: $approvalRouting->is_active ? 'activated' : 'deactivated',
            rule: $approvalRouting,
            userId: $request->user()?->getKey(),
            oldValues: $oldValues,
            newValues: $this->approvalRoutingAuditValues($approvalRouting),
        );

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', $approvalRouting->is_active
                ? __('app.admin.approval_routing.activated')
                : __('app.admin.approval_routing.deactivated'));
    }

    public function destroyAuthorityRouting(Request $request, string $entity, ApprovalRoutingRule $approvalRouting): RedirectResponse
    {
        $entity = $this->findAuthorityEntity($entity);
        $this->ensureRoutingRuleBelongsToEntity($approvalRouting, $entity);

        $oldValues = $this->approvalRoutingAuditValues($approvalRouting);

        $this->logApprovalRoutingAudit(
            action: 'deleted',
            rule: $approvalRouting,
            userId: $request->user()?->getKey(),
            oldValues: $oldValues,
            newValues: null,
        );

        $approvalRouting->delete();

        return redirect()
            ->route('admin.entities.show', $entity)
            ->with('status', __('app.admin.approval_routing.deleted'));
    }

    private function findEntity(int|string $entity): Entity
    {
        return Entity::query()
            ->withTrashed()
            ->with(['group', 'users'])
            ->findOrFail($entity);
    }

    private function findAuthorityEntity(int|string $entity): Entity
    {
        $record = $this->findEntity($entity);

        abort_unless($record->group?->code === 'authorities', 404);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function ensureOfficialChangeUniqueness(Entity $entity, array $columns): void
    {
        foreach (['registration_no', 'national_id'] as $column) {
            $value = $columns[$column] ?? null;

            if (! filled($value)) {
                continue;
            }

            $exists = Entity::query()
                ->withTrashed()
                ->where($column, $value)
                ->whereKeyNot($entity->getKey())
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'profile_change_request' => __('app.admin.entities.profile_change_unique_error', [
                        'field' => $column === 'registration_no'
                            ? __('app.auth.registration_number')
                            : __('app.auth.organization_national_id'),
                    ]),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function ensureGovernmentIdentityUnchanged(Entity $entity, array $validated): void
    {
        foreach (['registration_no', 'national_id'] as $field) {
            if (! $entity->isImmutableRegistrationIdentityField($field)) {
                continue;
            }

            if (ProfileChangeRequests::normalizeValue($validated[$field] ?? null)
                !== ProfileChangeRequests::normalizeValue($entity->{$field})) {
                throw ValidationException::withMessages([
                    $field => __('app.admin.entities.registration_identity_locked'),
                ]);
            }
        }
    }

    private function ensureRoutingRuleBelongsToEntity(ApprovalRoutingRule $rule, Entity $entity): void
    {
        abort_unless($rule->target_entity_id === $entity->getKey(), 404);
    }

    /**
     * @return array<int, string>
     */
    private function approvalRoutingApprovalCodes(): array
    {
        return ['public_security', 'digital_economy', 'environment', 'municipalities', 'airports', 'drones', 'heritage', 'customs', 'military_border'];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function emptyApprovalRoutingConditions(): array
    {
        return [
            'project_nationalities' => [],
            'work_categories' => [],
            'release_methods' => [],
            'annex_flags' => [],
            'governorates' => [],
        ];
    }

    private function hasDuplicateBroadActiveRoutingRule(Entity $entity, string $approvalCode, ?int $ignoreRuleId = null): bool
    {
        return ApprovalRoutingRule::query()
            ->where('request_type', 'application')
            ->where('approval_code', $approvalCode)
            ->where('target_entity_id', $entity->getKey())
            ->where('is_active', true)
            ->when($ignoreRuleId !== null, fn (Builder $query): Builder => $query->whereKeyNot($ignoreRuleId))
            ->get()
            ->contains(fn (ApprovalRoutingRule $rule): bool => $this->approvalRoutingConditionsAreEmpty($rule->conditions));
    }

    /**
     * @param  array<string, mixed>|null  $conditions
     */
    private function approvalRoutingConditionsAreEmpty(?array $conditions): bool
    {
        return collect($this->emptyApprovalRoutingConditions())
            ->every(fn (array $default, string $key): bool => empty(data_get($conditions ?? [], $key, [])));
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalRoutingAuditValues(ApprovalRoutingRule $rule): array
    {
        return [
            'name' => $rule->name,
            'request_type' => $rule->request_type,
            'approval_code' => $rule->approval_code,
            'target_entity_id' => $rule->target_entity_id,
            'priority' => (int) $rule->priority,
            'is_active' => (bool) $rule->is_active,
            'conditions' => $rule->conditions ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function logApprovalRoutingAudit(string $action, ApprovalRoutingRule $rule, ?int $userId, ?array $oldValues, ?array $newValues): void
    {
        ApprovalRoutingRuleAudit::query()->create([
            'approval_routing_rule_id' => $rule->getKey(),
            'changed_by_user_id' => $userId,
            'rule_name' => $rule->name,
            'action' => $action,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }

    private function userHasEntityRole(User $user, Entity $entity, string $roleName): bool
    {
        return $user->roleNamesForEntity($entity)->contains($roleName);
    }

    private function entityHasActiveMember(Entity $entity, int $userId): bool
    {
        return $entity->users()
            ->where('users.id', $userId)
            ->where('users.status', 'active')
            ->wherePivot('status', 'active')
            ->exists();
    }

    /**
     * @param  array<int, string|null>  $roles
     * @return array<int, string>
     */
    private function validatedRolesForEntity(Entity $entity, array $roles): array
    {
        $normalizedRoles = collect($roles)
            ->map(fn (mixed $role): string => trim((string) $role))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($normalizedRoles === []) {
            throw ValidationException::withMessages([
                'roles' => __('app.admin.users.roles_required'),
            ]);
        }

        $allowedRoles = $this->roleAssignmentService
            ->allowedRolesForEntity($entity)
            ->pluck('name')
            ->all();

        $invalidRoles = array_values(array_diff($normalizedRoles, $allowedRoles));

        if ($invalidRoles !== []) {
            throw ValidationException::withMessages([
                'roles' => __('app.admin.users.invalid_roles_for_entity'),
            ]);
        }

        return $normalizedRoles;
    }

    private function logRoleAssignmentAudit(User $user, Entity $entity, string $roleName, string $action, ?int $changedByUserId): void
    {
        UserRoleAssignmentAudit::query()->create([
            'user_id' => $user->getKey(),
            'entity_id' => $entity->getKey(),
            'changed_by_user_id' => $changedByUserId,
            'role_name' => $roleName,
            'action' => $action,
        ]);
    }
}

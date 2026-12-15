<?php

namespace App\Http\Controllers\Authority;

use App\Http\Controllers\Controller;
use App\Models\Application as FilmApplication;
use App\Models\ApplicationAuthorityApproval;
use App\Models\ApplicationAuthorityChangeRequest;
use App\Models\ApplicationCorrespondence;
use App\Models\ApplicationDocument;
use App\Models\ApplicationOfficialLetter;
use App\Models\Entity;
use App\Models\User;
use App\Notifications\InboxMessageNotification;
use App\Services\AuthorityEscalationService;
use App\Support\ApplicationWorkflowRegistry;
use App\Support\ApplicationCorrectionSections;
use App\Support\AuthorityApprovalSignal;
use App\Support\CsvExport;
use App\Support\NotificationRecipients;
use App\Support\UploadedFileStorage;
use App\Support\WorkflowMessageMetadata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApplicationInboxController extends Controller
{
    public function __construct(
        private readonly AuthorityEscalationService $authorityEscalationService,
    ) {}

    public function index(Request $request): View
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $filters = $this->directoryFilters($request);
        $approvals = $this->directoryQuery($filters, $user->getKey(), $entity, $approvalCodes)->newestFirst()->get();
        $approvalSignals = $approvals
            ->mapWithKeys(fn (ApplicationAuthorityApproval $approval): array => [
                $approval->getKey() => AuthorityApprovalSignal::forApproval($approval),
            ]);
        $approvalSlaSignals = $approvals
            ->mapWithKeys(fn (ApplicationAuthorityApproval $approval): array => [
                $approval->getKey() => $this->authorityEscalationService->signalForApproval($approval, null, $entity),
            ]);
        $approvals = $approvals
            ->sortByDesc(function (ApplicationAuthorityApproval $approval) use ($approvalSignals, $approvalSlaSignals): int {
                $signal = $approvalSignals->get($approval->getKey(), [
                    'priority' => 0,
                    'at' => null,
                ]);
                $slaSignal = $approvalSlaSignals->get($approval->getKey(), [
                    'is_due_soon' => false,
                    'is_overdue' => false,
                    'is_escalated' => false,
                ]);

                return (((int) ($slaSignal['is_overdue'] ?? false) * 10) + ((int) ($slaSignal['is_due_soon'] ?? false) * 7) + ((int) ($slaSignal['is_escalated'] ?? false) * 5)) * 100_000_000_000_000_000
                    + ((int) ($signal['priority'] ?? 0) * 10_000_000_000_000_000)
                    + ((int) (($signal['at'] ?? null)?->timestamp ?? $approval->updated_at?->timestamp ?? 0) * 1_000_000)
                    + (int) $approval->getKey();
            })
            ->values();

        return view('authority.applications.index', [
            'user' => $user,
            'entity' => $entity,
            'notices' => ApplicationOfficialLetter::query()
                ->where('target_entity_id', $entity->id)->where('recipient_type', 'notice')
                ->where('status', 'issued')->latest('issued_at')
                ->paginate(10, ['serial_number', 'subject', 'issued_at', 'recipient_name', 'body', 'attachments'], 'notices_page')
                ->withQueryString(),
            'approvals' => $approvals,
            'approvalSignals' => $approvalSignals,
            'approvalSlaSignals' => $approvalSlaSignals,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'status' => $filters['status'] ?? 'all',
                'ownership' => $filters['ownership'] ?? 'all',
            ],
            'stats' => [
                'total' => $approvals->count(),
                'my_assigned' => $approvals->where('assigned_user_id', $user->getKey())->count(),
                'shared_inbox' => $approvals->whereNull('assigned_user_id')->count(),
                'pending' => $approvals->where('status', 'pending')->count(),
                'in_review' => $approvals->where('status', 'in_review')->count(),
                'changes_requested' => $approvals->where('status', 'changes_requested')->count(),
                'resolved' => $approvals->whereIn('status', ['approved', 'rejected'])->count(),
                'updates' => $approvalSignals->where('key', 'request_update')->count(),
                'official_books' => $approvalSignals->where('key', 'official_book_issued')->count(),
                'due_soon' => $approvalSlaSignals->where('is_due_soon', true)->count(),
                'overdue' => $approvalSlaSignals->where('is_overdue', true)->count(),
                'escalated' => $approvals->whereNotNull('escalated_at')->count(),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $filters = $this->directoryFilters($request);
        $approvals = $this->directoryQuery($filters, $user->getKey(), $entity, $approvalCodes)->newestFirst()->get();

        $rows = $approvals->map(fn (ApplicationAuthorityApproval $approval): array => [
            $approval->application?->code ?? '',
            $approval->application?->project_name ?? '',
            $approval->application?->entity?->displayName() ?? '',
            $approval->application?->submittedBy?->displayName() ?? '',
            $approval->localizedAuthority(),
            $approval->localizedStatus(),
            $approval->application?->submitted_at?->format('Y-m-d H:i') ?? '',
        ])->all();

        return CsvExport::download(
            filename: 'authority-inbox-'.now()->format('Ymd-His').'.csv',
            headers: [
                __('app.admin.applications.application'),
                __('app.applications.project_name'),
                __('app.admin.applications.entity'),
                __('app.authority.applications.applicant'),
                __('app.admin.applications.authority'),
                __('app.applications.status'),
                __('app.admin.scouting.submitted_at'),
            ],
            rows: $rows,
        );
    }

    public function show(Request $request, string $application): View
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);
        $record->load([
            'statusHistory.user',
            'documents.uploadedBy',
            'documents.reviewedBy',
            'correspondences.createdBy',
            'authorityApprovals.reviewedBy',
            'authorityApprovals.changeRequests.requestedBy',
            'authorityApprovals.routingRule',
        ]);
        $currentApproval = $this->currentApprovalForEntity($record, $entity, $approvalCodes);

        abort_unless($currentApproval, 404);
        $currentApproval->loadMissing('routingRule');
        $currentApproval->loadMissing(['changeRequests.requestedBy']);

        $approvalSignal = AuthorityApprovalSignal::forApproval($currentApproval);

        if (($approvalSignal['key'] ?? null) === 'official_book_issued') {
            $approvalSignal = [
                'active' => false,
                'key' => null,
                'label' => null,
                'summary' => null,
                'class' => 'secondary',
                'priority' => 0,
                'at' => null,
            ];
        }

        return view('authority.applications.show', [
            'user' => $user,
            'entity' => $entity,
            'application' => $record,
            'currentApproval' => $currentApproval,
            'approvalSignal' => $approvalSignal,
            'approvalSlaSignal' => $this->authorityEscalationService->signalForApproval($currentApproval, null, $entity),
            'statusHistory' => $record->statusHistory,
            'documents' => $record->documents,
            'correspondences' => $record->correspondences,
            'authorityApprovals' => $record->authorityApprovals,
            'authorityAnnexSections' => $this->authorityAnnexSections($record, $currentApproval),
            'correctionSectionOptions' => ApplicationCorrectionSections::options(),
            'authorityChangeRequests' => $currentApproval->changeRequests,
        ]);
    }

    public function printForms(Request $request, string $application): View
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);
        $approval = $this->currentApprovalForEntity($record, $entity, $approvalCodes);

        abort_unless($approval, 404);
        $approval->loadMissing('routingRule');

        return view('applications.forms-print', [
            'application' => $record,
            'onlySections' => $this->authorityAnnexSections($record, $approval),
            'requestedForm' => $request->query('form'),
            'backUrl' => route('authority.applications.show', $record).'#authority-documents',
        ]);
    }

    public function updateApproval(Request $request, string $application): RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);
        $approval = $this->currentApprovalForEntity($record, $entity, $approvalCodes);

        abort_unless($approval, 404);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'in_review', 'changes_requested', 'approved', 'rejected'])],
            'note' => [
                Rule::requiredIf(fn (): bool => in_array($request->string('status')->toString(), ['changes_requested', 'rejected'], true)),
                'nullable',
                'string',
                'max:2000',
            ],
            'change_requests' => [
                Rule::requiredIf(fn (): bool => $request->string('status')->toString() === 'changes_requested'),
                'nullable',
                'array',
                'min:1',
                'max:20',
            ],
            'change_requests.*.section_key' => [
                'required_with:change_requests',
                Rule::in(ApplicationCorrectionSections::keys()->all()),
            ],
            'change_requests.*.details' => ['required_with:change_requests', 'string', 'max:3000'],
            'change_requests.*.attachment' => ['nullable', 'file', 'max:10240', 'mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png'],
        ]);

        if (in_array($validated['status'], ['changes_requested', 'approved', 'rejected'], true)) {
            abort_unless($user->can('applications.approve'), 403);
        }

        if ($approval->status === 'changes_requested') {
            return redirect()
                ->route('authority.applications.show', $record)
                ->withErrors(['status' => __('app.authority_change_requests.waiting_applicant_locked')]);
        }

        $request->validate([
            'response_attachment' => [
                'nullable',
                'file',
                'max:10240',
                'mimes:pdf,doc,docx,jpg,jpeg,png',
            ],
        ]);

        $approvalData = [
            'status' => $validated['status'],
            'note' => ($validated['note'] ?? null) ?: null,
            'reviewed_by_user_id' => $user->getKey(),
            'decided_at' => in_array($validated['status'], ['changes_requested', 'approved', 'rejected'], true) ? now() : null,
        ];

        if ($request->hasFile('response_attachment')) {
            if ($approval->response_attachment_path) {
                Storage::disk('local')->delete($approval->response_attachment_path);
            }

            $file = $request->file('response_attachment');
            $approvalData += [
                'response_attachment_path' => UploadedFileStorage::store($file, 'authority-approval-books/'.$record->getKey()),
                'response_attachment_name' => $file->getClientOriginalName(),
                'response_attachment_mime_type' => $file->getClientMimeType(),
                'response_attachment_size' => $file->getSize(),
                'response_attachment_uploaded_at' => now(),
            ];
        }

        $changeRequestCount = 0;

        DB::transaction(function () use ($approval, $approvalData, $record, $validated, $request, $user, &$changeRequestCount): void {
            $approval->forceFill($approvalData)->save();

            if ($validated['status'] === 'changes_requested') {
                $approval->changeRequests()
                    ->whereIn('status', [ApplicationAuthorityChangeRequest::STATUS_REQUESTED, ApplicationAuthorityChangeRequest::STATUS_RESUBMITTED])
                    ->update([
                        'status' => ApplicationAuthorityChangeRequest::STATUS_RESOLVED,
                        'resolved_at' => now(),
                        'updated_at' => now(),
                    ]);

                foreach ((array) ($validated['change_requests'] ?? []) as $index => $item) {
                    $file = $request->file("change_requests.{$index}.attachment");

                    $approval->changeRequests()->create([
                        'application_id' => $record->getKey(),
                        'section_key' => $item['section_key'],
                        'section_label' => ApplicationCorrectionSections::label($item['section_key']),
                        'details' => $item['details'],
                        'attachment_path' => $file ? UploadedFileStorage::store($file, 'authority-change-requests/'.$record->getKey()) : null,
                        'attachment_name' => $file?->getClientOriginalName(),
                        'attachment_mime_type' => $file?->getClientMimeType(),
                        'attachment_size' => $file?->getSize(),
                        'status' => ApplicationAuthorityChangeRequest::STATUS_REQUESTED,
                        'requested_by_user_id' => $user->getKey(),
                        'requested_at' => now(),
                    ]);

                    $changeRequestCount++;
                }

                $record->forceFill([
                    'status' => 'needs_clarification',
                    'current_stage' => 'clarification',
                    'review_note' => $validated['note'],
                ])->save();

                return;
            }

            if (in_array($validated['status'], ['approved', 'rejected'], true)) {
                $approval->changeRequests()
                    ->whereIn('status', [ApplicationAuthorityChangeRequest::STATUS_REQUESTED, ApplicationAuthorityChangeRequest::STATUS_RESUBMITTED])
                    ->update([
                        'status' => ApplicationAuthorityChangeRequest::STATUS_RESOLVED,
                        'resolved_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $statuses = $record->authorityApprovals()->pluck('status');
            $record->forceFill([
                'current_stage' => $statuses->contains(fn (string $status): bool => in_array($status, ['pending', 'in_review', 'changes_requested'], true))
                    ? 'authority_review'
                    : 'final_decision',
            ])->save();
        });

        $approval->refresh();

        $record->statusHistory()->create([
            'user_id' => $user->getKey(),
            'status' => $record->status,
            'note' => __('app.workflow.history.authority_updated', [
                'authority' => $approval->localizedAuthority(),
                'status' => $approval->localizedStatus(),
            ]),
            'metadata' => [
                'type' => 'authority_status_updated',
                'approval_id' => $approval->getKey(),
                'authority_code' => $approval->authority_code,
                'authority_label' => $approval->localizedAuthority(),
                'approval_status' => $approval->status,
                'approval_status_label' => $approval->localizedStatus(),
                'assigned_user_id' => $approval->assigned_user_id,
                'assigned_user_name' => $approval->assignedTo?->displayName(),
                'reason' => ($validated['note'] ?? null) ?: null,
                'change_request_count' => $changeRequestCount,
            ],
            'happened_at' => now(),
        ]);

        $notificationType = $validated['status'] === 'changes_requested'
            ? 'authority_changes_requested'
            : 'authority_approval_updated';
        $notificationBody = $validated['status'] === 'changes_requested'
            ? __('app.notifications.authority_changes_requested_body', [
                'authority' => $approval->localizedAuthority(),
                'count' => $changeRequestCount,
            ])
            : __('app.notifications.authority_approval_updated_body', [
                'authority' => $approval->localizedAuthority(),
                'status' => $approval->localizedStatus(),
            ]);

        NotificationRecipients::except(NotificationRecipients::adminUsers(), $user->getKey())
            ->each(fn ($recipient) => $recipient->notify(new InboxMessageNotification(
                typeKey: $notificationType,
                title: $record->project_name,
                body: $notificationBody,
                routeName: 'admin.applications.show',
                routeParameters: ['application' => $record->getKey()],
                meta: WorkflowMessageMetadata::application($record),
            )));

        NotificationRecipients::except(NotificationRecipients::applicationApplicants($record), $user->getKey())
            ->each(fn ($recipient) => $recipient->notify(new InboxMessageNotification(
                typeKey: $notificationType,
                title: $record->project_name,
                body: $notificationBody,
                routeName: 'applications.show',
                routeParameters: ['application' => $record->getKey()],
                meta: WorkflowMessageMetadata::application($record),
            )));

        return redirect()
            ->route('authority.applications.show', $record)
            ->with('status', __('app.workflow.approval_updated'));
    }

    public function downloadApprovalAttachment(Request $request, string $application, ApplicationAuthorityApproval $approval): StreamedResponse|RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);

        $authorizedApproval = ApplicationAuthorityApproval::query()
            ->whereKey($approval->getKey())
            ->where('application_id', $record->getKey())
            ->where(fn (Builder $query): Builder => $this->restrictApprovalsToAuthority($query, $user->getKey(), $entity, $approvalCodes))
            ->firstOrFail();

        if (! $authorizedApproval->response_attachment_path || ! Storage::disk('local')->exists($authorizedApproval->response_attachment_path)) {
            return redirect()
                ->route('authority.applications.show', $record)
                ->withErrors(['response_attachment' => __('app.approvals.response_book_missing')]);
        }

        return Storage::disk('local')->download(
            $authorizedApproval->response_attachment_path,
            $authorizedApproval->response_attachment_name ?: basename($authorizedApproval->response_attachment_path),
        );
    }

    public function downloadChangeRequestAttachment(Request $request, string $application, ApplicationAuthorityChangeRequest $changeRequest): StreamedResponse|RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);

        $authorizedRequest = ApplicationAuthorityChangeRequest::query()
            ->whereKey($changeRequest->getKey())
            ->where('application_id', $record->getKey())
            ->whereHas('approval', fn (Builder $query): Builder => $this->restrictApprovalsToAuthority($query, $user->getKey(), $entity, $approvalCodes))
            ->firstOrFail();

        if (! $authorizedRequest->attachment_path || ! Storage::disk('local')->exists($authorizedRequest->attachment_path)) {
            return redirect()
                ->route('authority.applications.show', $record)
                ->withErrors(['change_request_attachment' => __('app.authority_change_requests.attachment_missing')]);
        }

        return Storage::disk('local')->download(
            $authorizedRequest->attachment_path,
            $authorizedRequest->attachment_name ?: basename($authorizedRequest->attachment_path),
        );
    }

    public function storeCorrespondence(Request $request, string $application): RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);

        $validated = $request->validate([
            'recipient_type' => ['required', Rule::in([
                ApplicationCorrespondence::RECIPIENT_ALL,
                ApplicationCorrespondence::RECIPIENT_RFC,
            ])],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png'],
        ]);

        $attachmentPath = null;
        $attachmentName = null;
        $attachmentMime = null;

        if ($request->file('attachment')) {
            $attachmentPath = UploadedFileStorage::store($request->file('attachment'), 'application-correspondence/'.$record->getKey());
            $attachmentName = $request->file('attachment')->getClientOriginalName();
            $attachmentMime = $request->file('attachment')->getClientMimeType();
        }

        $message = $record->correspondences()->create([
            'created_by_user_id' => $user->getKey(),
            'sender_type' => 'authority',
            'sender_name' => $entity->displayName(),
            'recipient_type' => $validated['recipient_type'],
            'subject' => $validated['subject'] ?: null,
            'message' => $validated['message'],
            'attachment_path' => $attachmentPath,
            'attachment_name' => $attachmentName,
            'attachment_mime_type' => $attachmentMime,
        ]);

        $record->statusHistory()->create([
            'user_id' => $user->getKey(),
            'status' => $record->status,
            'note' => __('app.correspondence.history.authority_message'),
            'happened_at' => now(),
        ]);

        if (in_array($validated['recipient_type'], [
            ApplicationCorrespondence::RECIPIENT_ALL,
            ApplicationCorrespondence::RECIPIENT_RFC,
        ], true)) {
            NotificationRecipients::except(NotificationRecipients::adminUsers(), $user->getKey())
                ->each(fn ($recipient) => $recipient->notify(new InboxMessageNotification(
                    typeKey: 'application_correspondence',
                    title: $message->subject ?: __('app.contact_center.request_fallback_title', ['code' => $record->code]),
                    body: str($message->message)->limit(140)->toString(),
                    routeName: 'admin.applications.show',
                    routeParameters: ['application' => $record->getKey()],
                    meta: WorkflowMessageMetadata::application($record),
                )));
        }

        if ($validated['recipient_type'] === ApplicationCorrespondence::RECIPIENT_ALL) {
            NotificationRecipients::except(NotificationRecipients::applicationSubmitter($record), $user->getKey())
                ->each(fn ($recipient) => $recipient->notify(new InboxMessageNotification(
                    typeKey: 'application_correspondence',
                    title: $message->subject ?: __('app.contact_center.request_fallback_title', ['code' => $record->code]),
                    body: str($message->message)->limit(140)->toString(),
                    routeName: 'applications.show',
                    routeParameters: ['application' => $record->getKey()],
                    meta: WorkflowMessageMetadata::application($record),
                )));
        }

        return redirect()
            ->route('authority.applications.show', $record)
            ->with('status', __('app.correspondence.sent'));
    }

    public function downloadDocument(Request $request, string $application, string $document): StreamedResponse|RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);
        $documentRecord = ApplicationDocument::query()
            ->where('application_id', $record->getKey())
            ->findOrFail($document);

        if (! Storage::disk('local')->exists($documentRecord->file_path)) {
            return redirect()
                ->route('authority.applications.show', $record)
                ->withErrors(['document' => __('app.documents.file_missing')]);
        }

        return Storage::disk('local')->download($documentRecord->file_path, $documentRecord->original_name);
    }

    public function downloadCorrespondenceAttachment(Request $request, string $application, string $correspondence): StreamedResponse|RedirectResponse
    {
        [$user, $entity, $approvalCodes] = $this->authorityContext($request);
        $record = $this->findAuthorityApplication($application, $user->getKey(), $entity, $approvalCodes);
        $message = ApplicationCorrespondence::query()
            ->where('application_id', $record->getKey())
            ->findOrFail($correspondence);

        if (! $message->attachment_path || ! Storage::disk('local')->exists($message->attachment_path)) {
            return redirect()
                ->route('authority.applications.show', $record)
                ->withErrors(['correspondence' => __('app.correspondence.file_missing')]);
        }

        return Storage::disk('local')->download($message->attachment_path, $message->attachment_name ?: basename($message->attachment_path));
    }

    /**
     * @return array{0: User, 1: Entity, 2: array<int, string>}
     */
    private function authorityContext(Request $request): array
    {
        $user = $request->user();
        $entity = $user?->primaryEntity();

        abort_unless($user && $entity && $entity->group?->code === 'authorities', 404);
        abort_unless($user->can('applications.view.entity'), 403);

        $approvalCodes = ApplicationWorkflowRegistry::approvalCodesForEntity($entity);

        return [$user, $entity, $approvalCodes];
    }

    /**
     * @param  array<int, string>  $approvalCodes
     */
    private function findAuthorityApplication(string $application, int $userId, Entity $entity, array $approvalCodes): FilmApplication
    {
        return FilmApplication::query()
            ->with(['entity.group', 'submittedBy', 'reviewedBy', 'assignedTo', 'authorityApprovals.reviewedBy', 'authorityApprovals.assignedTo', 'authorityApprovals.entity', 'authorityApprovals.routingRule'])
            ->whereHas('authorityApprovals', fn (Builder $query): Builder => $this->restrictApprovalsToAuthority($query, $userId, $entity, $approvalCodes))
            ->findOrFail($application);
    }

    /**
     * @return array<int, string>
     */
    private function authorityAnnexSections(FilmApplication $application, ApplicationAuthorityApproval $approval): array
    {
        // A governorate-only rule must not fall back to the full set of populated forms.
        if ($approval->authority_code === 'capital_governor') {
            return ['filming_locations'];
        }
        if (in_array($approval->authority_code, \App\Support\RfcRouting::REVIEW_ONLY, true)) {
            return ['imported_equipment'];
        }

        $annexFlags = collect((array) data_get($approval->routingRule?->conditions ?? [], 'annex_flags', []))
            ->filter(fn ($flag): bool => filled($flag))
            ->map(fn ($flag): string => (string) $flag)
            ->values();

        if ($annexFlags->isNotEmpty()) {
            return $annexFlags
                ->flatMap(fn (string $flag): array => $this->annexSectionsForRoutingFlag($flag))
                ->unique()
                ->values()
                ->all();
        }

        return $this->filledAnnexSections($application);
    }

    /**
     * @return array<int, string>
     */
    private function annexSectionsForRoutingFlag(string $flag): array
    {
        if (str_starts_with($flag, 'site_') || str_starts_with($flag, 'location_type_')) {
            return ['filming_locations'];
        }
        if (str_starts_with($flag, 'imported_equipment_') || $flag === 'foreign_crew_luggage') {
            return ['equipment_travelers', 'imported_equipment'];
        }

        return match ($flag) {
            'work_content_confirmed' => ['work_content_summary'],
            'cast_crew' => ['cast_crew'],
            'filming_locations' => ['filming_locations'],
            'special_location_requirements',
            'special_requirement_road_closures',
            'special_requirement_police_presence',
            'special_requirement_armed_forces',
            'special_requirement_regular_aerial_filming',
            'special_requirement_drone_filming',
            'special_requirement_special_effects',
            'special_requirement_construction_work',
            'special_requirement_animals',
            'special_requirement_weapons',
            'special_requirement_other' => ['filming_locations', 'special_location_requirements'],
            'safety_guidelines' => ['safety_guidelines'],
            'imported_equipment' => ['equipment_travelers', 'imported_equipment'],
            'public_security_support' => ['filming_locations', 'public_security_support'],
            'military_support' => ['filming_locations', 'military_support'],
            'airport_filming' => ['airport_filming', 'airport_people'],
            'governmental_scenes' => ['governmental_scenes'],
            'location_type_religious_sites',
            'location_type_museums',
            'location_type_archaeological_sites',
            'location_type_border_areas',
            'location_type_petra',
            'location_type_reserves' => ['filming_locations'],
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    private function filledAnnexSections(FilmApplication $application): array
    {
        $annex = (array) data_get($application->metadata ?? [], 'annex', []);

        return collect([
            'work_content_summary' => $this->annexValuesHaveData(data_get($annex, 'work_content_summary', [])),
            'cast_crew' => $this->annexRowsHaveData(data_get($annex, 'cast_crew', [])),
            'filming_locations' => $this->annexRowsHaveData(data_get($annex, 'filming_locations', [])),
            'special_location_requirements' => $this->annexRowsHaveData(data_get($annex, 'special_location_requirements', [])),
            'safety_guidelines' => (bool) data_get($annex, 'safety_guidelines.acknowledged') || filled(data_get($annex, 'safety_guidelines.notes')),
            'imported_equipment' => $this->annexRowsHaveData(data_get($annex, 'imported_equipment', [])) || $this->annexRowsHaveData(data_get($annex, 'equipment_travelers', [])),
            'public_security_support' => $this->annexRowsHaveData(data_get($annex, 'public_security_support', [])),
            'military_support' => $this->annexRowsHaveData(data_get($annex, 'military_support', [])),
            'airport_filming' => $this->annexValuesHaveData(data_get($annex, 'airport_filming', [])),
            'airport_people' => $this->annexRowsHaveData(data_get($annex, 'airport_people', [])),
            'governmental_scenes' => $this->annexRowsHaveData(data_get($annex, 'governmental_scenes', [])),
        ])
            ->filter()
            ->keys()
            ->values()
            ->all();
    }

    private function annexRowsHaveData(mixed $rows): bool
    {
        return collect((array) $rows)
            ->contains(fn ($row): bool => is_array($row) && $this->annexValuesHaveData($row));
    }

    private function annexValuesHaveData(mixed $values): bool
    {
        return collect(Arr::dot((array) $values))
            ->contains(fn ($value): bool => filled($value));
    }

    /**
     * @return array{q:string,status:string}
     */
    private function directoryFilters(Request $request): array
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['all', 'pending', 'in_review', 'changes_requested', 'approved', 'rejected'])],
            'ownership' => ['nullable', Rule::in(['all', 'mine', 'shared'])],
        ]);

        return [
            'q' => $validated['q'] ?? '',
            'status' => $validated['status'] ?? 'all',
            'ownership' => $validated['ownership'] ?? 'all',
        ];
    }

    /**
     * @param  array{q:string,status:string}  $filters
     * @param  array<int, string>  $approvalCodes
     */
    private function directoryQuery(array $filters, int $userId, Entity $entity, array $approvalCodes): Builder
    {
        $query = ApplicationAuthorityApproval::query()
            ->with([
                'application' => fn ($builder) => $builder
                    ->with(['entity', 'submittedBy', 'officialLetters'])
                    ->withMax([
                        'correspondences as last_external_correspondence_at' => fn (Builder $query): Builder => $query->whereIn('sender_type', ['admin', 'applicant']),
                    ], 'created_at'),
                'assignedTo',
                'reviewedBy',
                'entity',
            ])
            ->where(fn (Builder $builder): Builder => $this->restrictApprovalsToAuthority($builder, $userId, $entity, $approvalCodes));

        if (filled($filters['q'])) {
            $search = trim($filters['q']);
            $query->where(function (Builder $builder) use ($search): void {
                $builder
                    ->whereHas('application', fn (Builder $applicationQuery): Builder => $applicationQuery
                        ->where('code', 'like', '%'.$search.'%')
                        ->orWhere('project_name', 'like', '%'.$search.'%'))
                    ->orWhereHas('application.entity', fn (Builder $entityQuery): Builder => $entityQuery
                        ->where('name_en', 'like', '%'.$search.'%')
                        ->orWhere('name_ar', 'like', '%'.$search.'%'));
            });
        }

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        if (($filters['ownership'] ?? 'all') === 'mine') {
            $query->where('assigned_user_id', $userId);
        }

        if (($filters['ownership'] ?? 'all') === 'shared') {
            $query->whereNull('assigned_user_id');
        }

        return $query;
    }

    /**
     * @param  array<int, string>  $approvalCodes
     */
    private function restrictApprovalsToAuthority(Builder $query, int $userId, Entity $entity, array $approvalCodes): Builder
    {
        return $query->where(function (Builder $builder) use ($entity, $approvalCodes): void {
            $builder->where('entity_id', $entity->getKey());

            if ($approvalCodes !== []) {
                $builder->orWhere(function (Builder $legacyQuery) use ($approvalCodes): void {
                    $legacyQuery
                        ->whereNull('entity_id')
                        ->whereIn('authority_code', $approvalCodes);
                });
            }
        })->where(function (Builder $builder) use ($userId): void {
            $builder
                ->whereNull('assigned_user_id')
                ->orWhere('assigned_user_id', $userId);
        });
    }

    /**
     * @param  array<int, string>  $approvalCodes
     */
    private function currentApprovalForEntity(FilmApplication $application, Entity $entity, array $approvalCodes): ?ApplicationAuthorityApproval
    {
        $userId = request()->user()?->getKey();

        return $application->authorityApprovals
            ->filter(function (ApplicationAuthorityApproval $approval) use ($entity, $approvalCodes): bool {
                if ($approval->entity_id === $entity->getKey()) {
                    return true;
                }

                return $approval->entity_id === null && in_array($approval->authority_code, $approvalCodes, true);
            })
            ->filter(fn (ApplicationAuthorityApproval $approval): bool => $approval->assigned_user_id === null || $approval->assigned_user_id === $userId)
            ->sortBy(fn (ApplicationAuthorityApproval $approval): int => match ($approval->status) {
                'pending' => 0,
                'in_review' => 1,
                'changes_requested' => 2,
                default => 3,
            })
            ->first();
    }
}

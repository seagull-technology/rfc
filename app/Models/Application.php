<?php

namespace App\Models;

use App\Support\RfcRouting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Application extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'entity_id',
        'submitted_by_user_id',
        'project_name',
        'project_nationality',
        'project_nationalities',
        'work_category',
        'release_method',
        'planned_start_date',
        'planned_end_date',
        'estimated_crew_count',
        'estimated_budget',
        'project_summary',
        'status',
        'current_stage',
        'review_note',
        'final_decision_status',
        'final_decision_note',
        'final_permit_number',
        'final_letter_path',
        'final_letter_name',
        'final_letter_mime_type',
        'submitted_at',
        'reviewed_at',
        'reviewed_by_user_id',
        'final_decision_issued_at',
        'final_decision_issued_by_user_id',
        'assigned_to_user_id',
        'assigned_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'planned_start_date' => 'date',
            'planned_end_date' => 'date',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'final_decision_issued_at' => 'datetime',
            'assigned_at' => 'datetime',
            'estimated_budget' => 'decimal:2',
            'project_nationalities' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function projectNationalityCodes(): array
    {
        $codes = $this->project_nationalities;

        if (! is_array($codes) || blank($codes)) {
            $codes = data_get($this->metadata, 'project.nationalities', []);
        }

        if (blank($codes) && filled($this->project_nationality)) {
            $codes = [$this->project_nationality];
        }

        return collect((array) $codes)
            ->filter(fn ($code): bool => filled($code))
            ->map(fn ($code): string => (string) $code)
            ->unique()
            ->values()
            ->all();
    }

    public function projectNationalityLabels(): string
    {
        $labels = collect($this->projectNationalityCodes())
            ->map(fn (string $code): string => Nationality::labelFor($code))
            ->filter()
            ->values();

        return $labels->isNotEmpty()
            ? $labels->implode(app()->getLocale() === 'ar' ? '، ' : ', ')
            : __('app.dashboard.not_available');
    }

    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function finalDecisionIssuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'final_decision_issued_by_user_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(ApplicationStatusHistory::class)->orderByDesc('happened_at');
    }

    public function authorityApprovals(): HasMany
    {
        return $this->hasMany(ApplicationAuthorityApproval::class)->orderBy('id');
    }

    public function authorityChangeRequests(): HasMany
    {
        return $this->hasMany(ApplicationAuthorityChangeRequest::class)
            ->latest('requested_at')
            ->latest('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class)->latest();
    }

    public function permit(): HasOne
    {
        return $this->hasOne(Permit::class);
    }

    public function correspondences(): HasMany
    {
        return $this->hasMany(ApplicationCorrespondence::class)->latest();
    }

    public function requiredApprovalSummary(): string
    {
        // Several authorities can share one approval code. Keep the saved recipients distinct.
        $requirements = data_get($this->metadata, 'requirements', []);
        $targets = collect(data_get($requirements, 'official_book_targets', []))
            ->reject(fn ($row) => ($row['approval_code'] ?? null) === RfcRouting::NOTICE);
        $ids = $targets->pluck('target_entity_id')->filter()->unique()->values();
        $entities = $ids->isEmpty() ? collect() : Entity::query()->whereKey($ids->all())->get()->keyBy('id');
        $label = static fn (string $code): string => match (true) {
            str_starts_with($code, 'manual__') => __('app.routing.manual'),
            str_starts_with($code, 'location_support__') => __('app.routing.location_support'),
            default => __('app.applications.required_approval_options.'.$code),
        };
        $names = $targets->isEmpty()
            ? collect(data_get($requirements, 'required_approvals', []))->filter()->map($label)
            : $targets->map(fn ($target) => $entities->get($target['target_entity_id'] ?? null)?->displayName()
                ?: ($target['target_entity_name'] ?? null)
                ?: (filled($target['approval_code'] ?? null) ? $label($target['approval_code']) : null));

        return $names->filter()->unique()->join(app()->getLocale() === 'ar' ? '، ' : ', ')
            ?: __('app.applications.no_required_approvals');
    }

    public function canManageLetterRecipients(): bool
    {
        return $this->status === 'under_review'
            && in_array($this->current_stage, ['rfc_facilitation', 'authority_review'], true)
            && ! $this->finalDecisionIssued()
            && (filled(data_get($this->metadata, 'rfc_decision.official_books_prepared_at'))
                || filled(data_get($this->metadata, 'rfc_decision.facilitation_issued_at')));
    }

    public function excludesLetter(ApplicationOfficialLetter $letter): bool
    {
        if ($letter->isApplicantLetter() || $letter->status !== 'draft') {
            return false;
        }
        if (data_get($this->metadata, 'requirements.recipient_choices.'.$letter->target_entity_id) === 'exclude') {
            return true;
        }

        $target = collect(data_get($this->metadata, 'requirements.official_book_targets', []))
            ->firstWhere('target_entity_id', $letter->target_entity_id);

        return $target && $letter->isNotice() !== (($target['approval_code'] ?? null) === RfcRouting::NOTICE);
    }

    public function officialLetters(): HasMany
    {
        return $this->hasMany(ApplicationOfficialLetter::class)->latest();
    }

    public function annexSubmissions(): HasMany
    {
        return $this->hasMany(ApplicationAnnexSubmission::class)->latest('submitted_at')->latest('id');
    }

    public function pendingAnnexSubmission(): HasOne
    {
        return $this->hasOne(ApplicationAnnexSubmission::class)
            ->where('status', ApplicationAnnexSubmission::STATUS_SUBMITTED)
            ->latestOfMany('submitted_at');
    }

    public function wrapReport(): HasOne
    {
        return $this->hasOne(ApplicationWrapReport::class);
    }

    public function wrapReportAvailableDate(): ?Carbon
    {
        $wrapEndDate = data_get($this->metadata, 'schedule.phases.wrap.end_date');

        if (! filled($wrapEndDate)) {
            return null;
        }

        try {
            return Carbon::parse((string) $wrapEndDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public function wrapReportIsAvailable(?Carbon $today = null): bool
    {
        $availableDate = $this->wrapReportAvailableDate();

        if (! $availableDate) {
            return false;
        }

        $today ??= now()->startOfDay();

        return $today->greaterThanOrEqualTo($availableDate);
    }

    public function localizedStatus(): string
    {
        return __('app.statuses.'.Str::lower($this->status ?: 'draft'));
    }

    public function localizedStage(): string
    {
        return __('app.workflow.stages.'.Str::lower($this->current_stage ?: 'draft'));
    }

    public function canBeEditedByApplicant(): bool
    {
        return in_array($this->status, ['draft', 'needs_clarification'], true);
    }

    public function canBeSubmittedByApplicant(): bool
    {
        return $this->canBeEditedByApplicant();
    }

    public function foreignProducerUserId(): ?int
    {
        $userId = (int) data_get($this->metadata, 'international.account.user_id');

        return $userId > 0 ? $userId : null;
    }

    public function requiresForeignProducerApproval(): bool
    {
        return $this->foreignProducerUserId() !== null;
    }

    public function foreignProducerDeclarationIsSigned(): bool
    {
        $linkedUserId = $this->foreignProducerUserId();
        $declaration = (array) data_get($this->metadata, 'international.account.declaration', []);

        return $linkedUserId !== null
            && (bool) data_get($declaration, 'accepted')
            && filled(data_get($declaration, 'signed_at'))
            && (int) data_get($declaration, 'signed_by_user_id') === $linkedUserId;
    }

    public function foreignProducerApprovalIsSatisfied(): bool
    {
        return ! $this->requiresForeignProducerApproval()
            || $this->foreignProducerDeclarationIsSigned();
    }

    public function canReceiveApplicantDocuments(): bool
    {
        return ! in_array($this->status, ['approved', 'rejected'], true);
    }

    public function canUpdateApplicantAnnex(): bool
    {
        return $this->status !== 'draft'
            && $this->canReceiveApplicantDocuments()
            && ! $this->hasPendingAnnexSubmission();
    }

    public function hasPendingAnnexSubmission(): bool
    {
        if ($this->relationLoaded('annexSubmissions')) {
            return $this->annexSubmissions->contains(
                fn (ApplicationAnnexSubmission $submission): bool => $submission->isPending()
            );
        }

        if ($this->relationLoaded('pendingAnnexSubmission')) {
            return $this->pendingAnnexSubmission !== null;
        }

        return $this->annexSubmissions()->pending()->exists();
    }

    public function finalDecisionIssued(): bool
    {
        return filled($this->final_decision_status) && $this->final_decision_issued_at !== null;
    }

    public function hasResolvedAuthorityApprovals(): bool
    {
        if (! $this->relationLoaded('authorityApprovals')) {
            return ! $this->authorityApprovals()
                ->whereIn('status', ['pending', 'in_review', 'changes_requested'])
                ->exists();
        }

        return ! $this->authorityApprovals->contains(fn (ApplicationAuthorityApproval $approval): bool => in_array($approval->status, ['pending', 'in_review', 'changes_requested'], true));
    }

    public function hasRejectedAuthorityApproval(): bool
    {
        if (! $this->relationLoaded('authorityApprovals')) {
            return $this->authorityApprovals()
                ->where('status', 'rejected')
                ->exists();
        }

        return $this->authorityApprovals->contains(fn (ApplicationAuthorityApproval $approval): bool => $approval->status === 'rejected');
    }

    public function authorityRoutingStarted(): bool
    {
        // A notice-only request has no approval tasks. All intended notices must actually be issued.
        $targets = collect(data_get($this->metadata, 'requirements.official_book_targets', []));
        if ($targets->isNotEmpty() && $targets->every(fn ($row) => ($row['approval_code'] ?? null) === RfcRouting::NOTICE)
            && ! data_get($this->metadata, 'requirements.required_approvals')) {
            $issued = $this->relationLoaded('officialLetters')
                ? $this->officialLetters->where('recipient_type', 'notice')->where('status', 'issued')->pluck('target_entity_id')
                : $this->officialLetters()->where('recipient_type', 'notice')->where('status', 'issued')->pluck('target_entity_id');
            if ($targets->pluck('target_entity_id')->diff($issued)->isEmpty()) {
                return true;
            }
        }
        if ($this->relationLoaded('authorityApprovals')) {
            return $this->authorityApprovals->isNotEmpty();
        }

        return $this->authorityApprovals()->exists();
    }

    public function canBeFinallyDecided(): bool
    {
        if (! in_array($this->status, ['submitted', 'under_review', 'needs_clarification', 'approved', 'rejected'], true)) {
            return false;
        }

        if (! $this->authorityRoutingStarted()) {
            return false;
        }

        return $this->hasResolvedAuthorityApprovals() && $this->unsentLetterTargets()->isEmpty();
    }

    public function unsentLetterTargets(): \Illuminate\Support\Collection
    {
        // Use the saved recipients so subsequent changes to routing rules do not change a pending decision.
        $targets = collect(data_get($this->metadata, 'requirements.official_book_targets', []));
        if ($targets->isEmpty() || ! $this->canManageLetterRecipients()) {
            return collect();
        }

        $approvals = $this->authorityApprovals->pluck('entity_id');
        $latestNotices = $targets->contains('approval_code', RfcRouting::NOTICE)
            ? $this->officialLetters->where('recipient_type', 'notice')->sortByDesc('id')->unique('target_entity_id')
                ->where('status', 'issued')->pluck('target_entity_id')
            : collect();

        return $targets->filter(function ($target) use ($approvals, $latestNotices) {
            $sent = ($target['approval_code'] ?? null) === RfcRouting::NOTICE ? $latestNotices : $approvals;

            return filled($target['target_entity_id'] ?? null) && ! $sent->contains($target['target_entity_id']);
        });
    }
}

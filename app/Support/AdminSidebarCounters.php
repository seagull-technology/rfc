<?php

namespace App\Support;

use App\Models\Application as FilmApplication;
use App\Models\Entity;
use App\Models\ScoutingRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AdminSidebarCounters
{
    /**
     * @return array{registrations:int,applications:int,scouting_requests:int,contact_center:int}
     */
    public static function forUser(?User $user): array
    {
        $canViewRequests = $user?->can('applications.view.all');

        return [
            'registrations' => $user ? self::pendingRegistrations($user) : 0,
            'applications' => $canViewRequests ? self::requestCount(FilmApplication::query()) : 0,
            'scouting_requests' => $canViewRequests ? self::requestCount(ScoutingRequest::query()) : 0,
            'contact_center' => $canViewRequests
                ? $user->unreadNotifications()
                    ->whereIn('data->type_key', NotificationPresenter::inboxTypeKeys())
                    ->count()
                : 0,
        ];
    }

    public static function pendingRegistrations(User $user): int
    {
        if ($user->primaryEntity()?->code !== 'rfc-jordan'
            || NotificationRecipients::registrationReviewers($user->getKey())->isEmpty()) {
            return 0;
        }

        return Entity::query()
            ->where('status', 'pending_review')
            ->whereIn('registration_type', ['student', 'company', 'ngo', 'school'])
            ->count();
    }

    /** @param Builder<FilmApplication>|Builder<ScoutingRequest> $records */
    private static function requestCount(Builder $records): int
    {
        // Keep one row per request even when a clarification reply also put it back in intake.
        $hasDocuments = $records->getModel() instanceof FilmApplication;
        $records->select('status', 'submitted_at')
            ->selectRaw("CASE WHEN TRIM(review_note) <> '' THEN reviewed_at END AS review_note_at")
            ->whereNotIn('status', ['draft', 'needs_clarification', 'approved', 'rejected'])
            ->withMax([
                'statusHistory as last_clarification_at' => fn ($builder) => $builder->where('status', 'needs_clarification'),
            ], 'happened_at')
            ->withMax([
                'correspondences as last_applicant_correspondence_at' => fn ($builder) => $builder->where('sender_type', 'applicant'),
            ], 'created_at');

        if ($hasDocuments) {
            $records->withMax('documents as last_applicant_document_at', 'created_at');
        }

        // Older requests may have a review note without a clarification history entry.
        $clarification = DB::raw('COALESCE(last_clarification_at, review_note_at)');

        return DB::query()->fromSub($records, 'requests')
            ->where('status', 'submitted')
            ->orWhereColumn('submitted_at', '>=', $clarification)
            ->orWhereColumn('last_applicant_correspondence_at', '>=', $clarification)
            ->when($hasDocuments, fn ($query) => $query->orWhereColumn('last_applicant_document_at', '>=', $clarification))
            ->count();
    }
}

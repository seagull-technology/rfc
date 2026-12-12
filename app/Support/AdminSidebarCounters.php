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
        $responseTimes = ['submitted_at', 'last_applicant_correspondence_at'];
        $records->select('status', 'submitted_at', 'reviewed_at')
            ->selectRaw("CASE WHEN TRIM(review_note) <> '' THEN reviewed_at END AS review_note_at")
            ->whereNotIn('status', ['draft', 'needs_clarification', 'approved', 'rejected'])
            ->withMax([
                'statusHistory as last_clarification_at' => fn ($builder) => $builder->where('status', 'needs_clarification'),
            ], 'happened_at')
            ->withMax([
                'correspondences as last_applicant_correspondence_at' => fn ($builder) => $builder->where('sender_type', 'applicant'),
            ], 'created_at');

        if ($records->getModel() instanceof FilmApplication) {
            $records->withMax('documents as last_applicant_document_at', 'created_at');
            $responseTimes[] = 'last_applicant_document_at';
        }

        // Older requests may have a review note without a clarification history entry.
        $clarification = DB::raw('COALESCE(last_clarification_at, review_note_at)');

        $pending = DB::query()->fromSub($records, 'requests')->where('status', 'submitted');

        // A saved RFC decision handles all replies through reviewed_at. Viewing never changes it.
        foreach ($responseTimes as $responseAt) {
            $pending->orWhere(function ($query) use ($responseAt, $clarification) {
                $query->whereColumn($responseAt, '>=', $clarification)
                    ->where(fn ($review) => $review->whereNull('reviewed_at')
                        ->orWhereColumn($responseAt, '>', 'reviewed_at'));
            });
        }

        return $pending->count();
    }
}

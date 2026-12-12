<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AdminSidebarCounters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('notifications.index', [
            'notificationLayout' => $this->layoutFor($user),
            'notifications' => $user->notifications()->latest()->paginate(20),
            'title' => __('app.portal.notifications_all_title'),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $entity = $user->primaryEntity();
        abort_unless($user->isOperationallyActive() && $entity?->isOperationallyActive(), 403);

        return response()->json([
            'viewer' => $user->getKey().':'.$entity->getKey(),
            'unread' => $user->unreadNotifications()->count(),
            'registrations' => AdminSidebarCounters::pendingRegistrations($user),
            'items' => view('layouts.partials.admin-notification-items', [
                'layoutNotificationItems' => $user->notifications()->latest()->orderByDesc('id')->limit(5)->get(),
            ])->render(),
        ]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $unreadNotifications = $user->unreadNotifications();
        if ($request->hasHeader('X-Unread-Count')) {
            // Do not clear an alert that arrived while the dropdown was opening.
            $ids = $unreadNotifications->pluck('id');
            if ((string) $ids->count() !== $request->header('X-Unread-Count')) {
                return response()->json(['unread_count' => $ids->count(), 'marked_read' => 0], 409);
            }

            $markedRead = $ids->chunk(500)->sum(fn ($chunk) => $user->unreadNotifications()
                ->whereIn('id', $chunk)->update(['read_at' => now()]));
        } else {
            $markedRead = $unreadNotifications->update(['read_at' => now()]);
        }

        return response()->json([
            'marked_read' => $markedRead,
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    private function layoutFor(User $user): string
    {
        $entity = $user->primaryEntity();

        if ($user->isOperationallyActive() && $entity?->isOperationallyActive() && $user->canAccessAdminPanel($entity)) {
            return 'layouts.admin-dashboard';
        }

        if ($user->isOperationallyActive() && $entity?->isOperationallyActive() && $entity->group?->code === 'authorities') {
            return 'layouts.authority-dashboard';
        }

        return 'layouts.portal-dashboard';
    }
}

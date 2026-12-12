@forelse ($layoutNotificationItems as $notification)
    @php($notificationView = \App\Support\NotificationPresenter::present($notification))
    <a href="{{ $notificationView['url'] }}" class="iq-sub-card text-start admin-notification-item">
        <div class="d-flex align-items-center">
            <img class="p-1 avatar-40 rounded-pill bg-primary-subtle" src="{{ asset('images/logo.svg') }}" alt="img" loading="lazy">
            <div class="w-100 ms-3">
                <h6 class="mb-0">{{ $notificationView['title'] }}</h6>
                @if ($notificationView['highlight_active'])
                    <div class="notification-meta">
                        <span class="badge bg-{{ $notificationView['highlight_class'] }}">{{ $notificationView['highlight_title'] }}</span>
                        @if ($notificationView['highlight_summary'])
                            <span class="small text-muted">{{ $notificationView['highlight_summary'] }}</span>
                        @endif
                    </div>
                @endif
                <div class="d-flex justify-content-between align-items-center">
                    <p class="mb-0">{{ $notificationView['body'] }}</p>
                </div>
                <div><small class="float-end font-size-12">{{ $notification->created_at?->diffForHumans() }}</small></div>
            </div>
        </div>
    </a>
@empty
    <div class="p-3 text-muted">{{ __('app.admin.dashboard.notifications_empty') }}</div>
@endforelse

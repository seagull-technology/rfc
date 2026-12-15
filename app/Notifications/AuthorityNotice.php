<?php

namespace App\Notifications;

final class AuthorityNotice extends InboxMessageNotification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }
}

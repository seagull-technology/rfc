<?php

namespace App\Notifications;

use App\Models\Entity;
use App\Support\NotificationRecipients;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use LogicException;

class RegistrationSubmittedNotification extends InboxMessageNotification implements ShouldQueue
{
    public int $tries = 3;

    public int $timeout = 90;

    public int $backoff = 15;

    private readonly ?string $reviewUrl;

    public function __construct(Entity $entity)
    {
        parent::__construct(
            'registration_submitted',
            __('app.notifications.registration_submitted_title'),
            __('app.notifications.registration_submitted_body', [
                'id' => $entity->getKey(),
                'type' => $entity->localizedRegistrationType(),
            ]),
            'admin.entities.show',
            ['entity' => $entity->getKey()],
            ['entity_id' => $entity->getKey()],
        );

        $this->reviewUrl = parent::auditUrl(new \stdClass);
        $this->locale(app()->getLocale());
        $this->beforeCommit();
    }

    public function via(object $notifiable): array
    {
        return config('mail.registration_review_alerts') === true && filter_var($notifiable->email, FILTER_VALIDATE_EMAIL)
            ? ['database', 'mail']
            : ['database'];
    }

    public function viaConnections(): array
    {
        if (config('mail.registration_review_alerts') !== true) {
            return ['database' => 'sync'];
        }

        // Both writes share the registration transaction. Only the worker contacts SMTP.
        if (config('queue.connections.database.driver') !== 'database'
            || DB::connection(config('queue.connections.database.connection')) !== DB::connection()) {
            throw new LogicException('Registration delivery requires the database queue on the application database connection.');
        }

        return ['database' => 'sync', 'mail' => 'database'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === 'database') {
            return true;
        }

        return $channel === 'mail'
            && config('mail.registration_review_alerts') === true
            && filter_var($notifiable->email, FILTER_VALIDATE_EMAIL)
            && Entity::find($this->meta['entity_id'])?->isRegistrationReviewable()
            && NotificationRecipients::registrationReviewers($notifiable->getKey())->isNotEmpty();
    }

    public function auditUrl(object $notifiable): ?string
    {
        return $this->reviewUrl;
    }
}

<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The test alert of /_ops/health?push=… (DECISIONS.md §78.4): proves a phone can receive pushes.
 */
class HealthCheckPush extends Notification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('SkillOS')
            ->body('اعلان آزمایشی: اگه این رو می‌بینی، یادآوری مرور هم می‌رسه.')
            ->icon('/icon-192.png')
            ->badge('/badge-96.png')
            ->tag('health-check')
            ->data(['url' => route('profile.edit').'#reminders']);
    }
}

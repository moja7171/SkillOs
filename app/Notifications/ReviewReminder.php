<?php

namespace App\Notifications;

use App\Services\Review\ReviewQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The nightly «مرور امروز» phone alert (DECISIONS.md §78.3). Two buttons, both handled by
 * public/sw.js: «شروع مرور» opens the first card directly (`reviews.go`), «یه ساعت دیگه» calls
 * a signed snooze link in the background. Sent by `review:send-reminders`.
 */
class ReviewReminder extends Notification
{
    public function __construct(public readonly int $dueCount) {}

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
            ->title('مرور امروز')
            ->body($this->body())
            ->icon('/icon-192.png')
            ->badge('/badge-96.png')
            ->tag('review-reminder')
            ->renotify()
            ->action('شروع مرور', 'start')
            ->action('یه ساعت دیگه', 'snooze')
            ->data([
                'url' => route('reviews.go'),
                'snooze_url' => URL::temporarySignedRoute('reminders.snooze', now()->addHours(12), ['user' => $notifiable->getKey()]),
            ]);
    }

    /**
     * «۵ درس منتظر مرورن؛ حدود ۸ دقیقه.»
     */
    public function body(): string
    {
        $minutes = fa_num(ReviewQueue::estimatedMinutes($this->dueCount));

        return $this->dueCount === 1
            ? "یه درس منتظر مروره؛ حدود {$minutes} دقیقه."
            : fa_num($this->dueCount)." درس منتظر مرورن؛ حدود {$minutes} دقیقه.";
    }
}

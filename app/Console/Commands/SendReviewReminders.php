<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\ReviewReminder;
use App\Services\Review\ReviewQueue;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\WebPushChannel;
use Throwable;

/**
 * Sends each learner one nightly «مرور امروز» alert at their chosen time (DECISIONS.md §78.3)
 * — only when reviews are due and none was done today — plus the one-off alert an hour after
 * «یه ساعت دیگه». Runs every minute from routes/console.php (Schedule::call, because the host
 * disables proc_open). Pattern: English OS's SendsScheduledPush.
 */
class SendReviewReminders extends Command
{
    /** How long after the chosen time it may still go out (a late or missed cron run), without landing at bedtime. */
    public const GRACE_MINUTES = 60;

    protected $signature = 'review:send-reminders';

    protected $description = 'Send the nightly review reminder to learners with reviews due and none done today';

    public function handle(ReviewQueue $queue): int
    {
        $sent = 0;

        User::query()
            ->where('review_reminder_enabled', true)
            ->whereHas('pushSubscriptions')
            ->lazyById()
            ->each(function (User $user) use ($queue, &$sent): void {
                if ($this->remind($user, $queue)) {
                    $sent++;
                }
            });

        $this->info("Sent {$sent} review reminder(s).");

        return self::SUCCESS;
    }

    private function remind(User $user, ReviewQueue $queue): bool
    {
        $snoozeDue = $user->review_reminder_snoozed_until?->lte(now()) ?? false;
        $day = $snoozeDue ? today()->toDateString() : $this->dueWindowDay($user->review_reminder_time, $user->last_review_reminder_on);
        if ($day === null) {
            return false;
        }

        // Nothing to nudge about: already reviewed today, or nothing due.
        $dueCount = $queue->doneToday($user) > 0 ? 0 : $queue->due($user)->count();
        if ($dueCount === 0) {
            if ($snoozeDue) {
                $user->forceFill(['review_reminder_snoozed_until' => null])->save();
            }

            return false;
        }

        // Marked before sending: a slow or unreachable push service must not be retried every minute.
        $user->forceFill(['last_review_reminder_on' => $day, 'review_reminder_snoozed_until' => null])->save();
        $this->send($user, new ReviewReminder($dueCount));

        return true;
    }

    /**
     * The date of the latest occurrence of $time when the alert is due now (today's, or
     * yesterday's while today's hasn't come yet), or null when already sent for that day or
     * the grace window has closed.
     */
    private function dueWindowDay(string $time, ?CarbonInterface $lastSentOn): ?string
    {
        $chosen = now()->setTimeFromTimeString($time);
        if ($chosen->greaterThan(now())) {
            $chosen->subDay();
        }

        $day = $chosen->toDateString();
        if ($lastSentOn?->toDateString() === $day || $chosen->diffInMinutes(now()) > self::GRACE_MINUTES) {
            return null;
        }

        return $day;
    }

    /**
     * Straight through the push channel to see whether the push service accepted it; a refusal
     * is logged at error level so an unreachable service shows up instead of alerts silently
     * never arriving.
     */
    private function send(User $user, ReviewReminder $notification): void
    {
        $notification->id = (string) Str::uuid();

        try {
            $reports = app(WebPushChannel::class)->send($user, $notification);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        foreach ($reports as $report) {
            if (! $report->isSuccess()) {
                Log::error('Review reminder push was not accepted', [
                    'user_id' => $user->id,
                    'expired' => $report->isSubscriptionExpired(),
                    'reason' => Str::limit($report->getReason(), 200),
                ]);
            }
        }
    }
}

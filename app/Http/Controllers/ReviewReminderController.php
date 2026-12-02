<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings and the «یه ساعت دیگه» button of the nightly review reminder (DECISIONS.md §78.3).
 */
class ReviewReminderController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'review_reminder_enabled' => ['boolean'],
            'review_reminder_time' => ['required', 'date_format:H:i'],
        ]);

        $user = $request->user();
        $enabled = $request->boolean('review_reminder_enabled');
        $time = $validated['review_reminder_time'];

        // A time that has already passed today starts tomorrow instead of buzzing right away
        // for a moment that is gone; a time still ahead lets today's alert go out.
        $passed = now()->setTimeFromTimeString($time)->lte(now());
        $user->forceFill([
            'review_reminder_enabled' => $enabled,
            'review_reminder_time' => $time,
            'last_review_reminder_on' => $passed ? today() : ($user->last_review_reminder_on?->isToday() ? null : $user->last_review_reminder_on),
        ])->save();

        return redirect()->to(route('profile.edit').'#reminders')->with('status', 'reminders-updated');
    }

    /**
     * Called in the background by the service worker when «یه ساعت دیگه» is tapped. A signed,
     * expiring link (no session needed: the phone may not be signed in in that context).
     */
    public function snooze(User $user): JsonResponse
    {
        $user->forceFill(['review_reminder_snoozed_until' => now()->addHour()])->save();

        return response()->json(['snoozed_until' => $user->review_reminder_snoozed_until->toIso8601String()]);
    }
}

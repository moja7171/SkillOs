<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NotificationChannels\WebPush\PushSubscription;

/**
 * The phone's push subscription (DECISIONS.md §78.2), saved by the Alpine toggle right after
 * the browser subscribes. Always stored against the signed-in user, never an id the client
 * sends; the same endpoint saved again just updates its keys, and an endpoint last held by
 * someone else on a shared phone moves to this user.
 */
class PushSubscriptionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:'.PushSubscription::ENDPOINT_MAX_LENGTH],
            'key' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'encoding' => ['nullable', 'in:aes128gcm,aesgcm'],
        ]);

        $request->user()->updatePushSubscription($validated['endpoint'], $validated['key'], $validated['token'], $validated['encoding'] ?? 'aes128gcm');

        return response()->json(['subscribed' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['endpoint' => ['required', 'string', 'max:'.PushSubscription::ENDPOINT_MAX_LENGTH]]);

        $request->user()->deletePushSubscription($validated['endpoint']);

        return response()->json(['subscribed' => false]);
    }
}

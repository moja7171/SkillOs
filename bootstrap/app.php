<?php

use App\Http\Controllers\OpsController;
use App\Http\Controllers\ReviewReminderController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Deploy tasks over HTTP for shared hosting. Registered outside the `web` group on
        // purpose: no session/CSRF, so /_ops/migrate works before the database exists.
        then: function () {
            Route::get('_ops/{action}', OpsController::class)->name('ops');
            // «یه ساعت دیگه» on the nightly reminder (DECISIONS.md §78.3): the service worker
            // POSTs this in the background with no session or CSRF token, so the signed,
            // expiring URL is the whole authorization.
            Route::post('reminders/{user}/snooze', [ReviewReminderController::class, 'snooze'])
                ->middleware(['signed', 'throttle:10,1', SubstituteBindings::class])
                ->name('reminders.snooze');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Action URLs (POST/PUT/DELETE only) reached with GET — typically Back/Forward or a refresh
        // after a form submit. A 405 page helps nobody; return the learner to where they were.
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                $back = url()->previous();

                return redirect($back !== $request->fullUrl() ? $back : route('home'))
                    ->with('status', 'این عملیات فقط با دکمه انجام می‌شه؛ برگشتی به صفحه‌ی قبل.');
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

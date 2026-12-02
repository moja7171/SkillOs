<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The nightly review reminder (DECISIONS.md §78.3): on by default at 20:30 Tehran time, once a
 * day, and «یه ساعت دیگه» from the notification sets a one-off snooze.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('review_reminder_enabled')->default(true);
            $table->string('review_reminder_time', 5)->default('20:30');
            $table->date('last_review_reminder_on')->nullable();
            $table->timestamp('review_reminder_snoozed_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['review_reminder_enabled', 'review_reminder_time', 'last_review_reminder_on', 'review_reminder_snoozed_until']);
        });
    }
};

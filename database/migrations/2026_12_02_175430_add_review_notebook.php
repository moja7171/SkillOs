<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review notebook (DECISIONS.md §77): the authored note per lesson, the «X یا Y» comparison
 * cards per course, and the learner's review stage per lesson (1–4 → 1/3/7/21 days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->json('review_note')->nullable();
        });

        Schema::create('comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->unsignedSmallInteger('order')->default(0);
            $table->string('title');
            $table->string('a');
            $table->string('b');
            $table->json('rows');
            $table->json('when_to_use');
            $table->json('lesson_slugs');
            $table->timestamps();

            $table->unique(['course_id', 'key']);
        });

        Schema::table('mastery_records', function (Blueprint $table) {
            $table->unsignedTinyInteger('review_stage')->nullable();
        });

        // Existing records enter the ladder at the stage whose interval their level already
        // used (§3: learning 1 day, familiar 3, proficient 7, mastered 21), so no due date moves.
        foreach (['learning' => 1, 'familiar' => 2, 'proficient' => 3, 'mastered' => 4] as $level => $stage) {
            DB::table('mastery_records')->where('level', $level)->update(['review_stage' => $stage]);
        }
    }

    public function down(): void
    {
        Schema::table('mastery_records', function (Blueprint $table) {
            $table->dropColumn('review_stage');
        });
        Schema::dropIfExists('comparisons');
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('review_note');
        });
    }
};

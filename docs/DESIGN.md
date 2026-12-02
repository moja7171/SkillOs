# SkillOS — Product Design (v0.3)

> v0.3 follows the 2026-09-12 pivot (PRD.md v0.3, DECISIONS.md §12): fixed catalog of courses, lesson as the mastery unit, no Skill layer, AI only for evaluation. Algorithms and numbers live in `DECISIONS.md`.

## 1. Product Rules → Implementation Implications

| Rule | Implication in code |
|---|---|
| Catalog, not user topics | `courses`/`lessons` have no `user_id`; they are written only by `content:import`. |
| Lesson is the mastery unit | `mastery_records` is per (user, lesson). Course progress is an aggregate. |
| Enrollment is just user × course | `enrollments` = user × course, `last_activity_at` orders Home; the old schedule columns are unused (DECISIONS §70). |
| Logo | `<x-application-logo>` — amber rounded tile with a white rising path and a dark dot at the top (the learning path, «you are here»); same mark as `public/favicon.svg`. Wordmark: Skill**OS** with OS in accent. |
| One page per lesson | Only the lesson page shows tabs ویدیو / متن from `lesson_videos` + `lessons.content`; the session page is for practices and reviews. |
| AI evaluates only | The only runtime Gemini call is `evaluate_response`. |
| Mastery from evidence only | The only writer of `numeric_mastery` is `MasteryService::applyAttempt()`. |
| No raw scores | Numeric mastery and verdicts never reach a Blade view. |
| Reviews are a queue, not a plan | `ReviewQueue` computes today's reviews from `mastery_records`; nothing is scheduled ahead (DECISIONS §70). |
| Re-import is safe | Content is upserted by stable slugs/keys so attempts and mastery survive edits. |

## 2. Surfaces

| Surface | Route | Content | Primary action |
|---|---|---|---|
| Home | `/` | «دوره‌های من» (latest progress first, next lesson + progress), then the other courses; side column: review card + streak with this week's days (DECISIONS §70) | Continue a course / Start review |
| All courses | `/courses` | Catalog cards (title, outcome, lessons count, enrolled badge) | Enroll |
| Course | `/courses/{slug}` | Outcome, sources, lessons table (#, title, level, minutes, lock), enrollment config in sidebar | Continue (scoped) / Enroll |
| Lesson (course player) | `/courses/{slug}/lessons/{slug}` | Persistent curriculum sidebar on the left (sections, levels, current highlighted), tabs ویدیو / متن, key points, practices list, status / files / prerequisites, prev/next | Practice / Next lesson |
| Continue | `/courses/{slug}/learn` | Redirects to `Course::nextLessonFor` (first lesson not done, else first with practices left) | — |
| Session | `/session/{attempt}` | Practice: lesson text beside the task → hints → feedback → next unsolved practice of the same lesson. Review: recap (key points) → one 4-option question → answer + explanation → next review | Submit / Next |
| Review start | `POST /reviews/start` | Opens (or resumes) the next due review | — |

### 2.1 Session flow

| Step | System | Learner sees |
|---|---|---|
| Start | Load activity + lesson | Title, course, ~minutes |
| Practice | Render by form (mcq radios / textarea / code textarea) | The task |
| Evaluate | mcq → rule; otherwise Gemini with rubric → verdict + feedback | Feedback text only |
| Wrong | Show `hints[hint_level]`, increment, retry (max 2) | Hint, retry box |
| Exhausted | Show expected outcome; attempt = incorrect | Answer + explanation |
| Update | Store Attempt, apply mastery delta, set next review | New qualitative level if changed |
| Next | Practice: next unsolved practice of the lesson, else back to the lesson. Review: next due review | One next step, never another lesson |

### 2.2 Feedback state machine

```
submitted ──correct──▶ correct (hint_level==0) / correct_with_hint (hint_level>0)
    │
  wrong, hint_level<2 ──▶ show hint[hint_level]; hint_level++ ──▶ retry
    │
  wrong, hint_level==2 ──▶ show answer ──▶ incorrect
    │
  give up (any time) ──▶ incorrect
```

### 2.3 Visual system (approved mockup, 2026-09-12)

Persian UI, `dir="rtl"`, desktop-first. LeetCode-inspired density: top nav, main column + 360px side column, 1px-bordered cards (radius 10px, no shadows), badges for levels, a table for lesson lists, split-pane Session (learn content | practice).

| Token | Dark (default) | Light |
|---|---|---|
| bg / surface / surface2 | #0e1014 / #151820 / #1c2029 | #f5f6f8 / #ffffff / #f0f2f5 |
| line / line2 | #262b36 / #323847 | #e2e5ea / #d0d5dd |
| ink / muted / faint | #e7e9ef / #8e96a8 / #5c6474 | #171a21 / #5f6779 / #98a0b0 |
| accent (one, for CTAs and "Recommended") | #f0a020 | #d98a0b |
| ok / warn / bad | #2fbf8f / #f0a020 / #ef5a6f | #1a9f72 / #d98a0b / #d9384f |
| levels l0..l4 (not started → mastered) | #4b5263, #5b8def, #2fbf8f, #f0a020, #b58cff | #a3aab8, #3b6fd6, #1a9f72, #d98a0b, #8a5cf5 |

- Fonts: Vazirmatn (UI) + JetBrains Mono (code, durations). Persian digits in prose (`fa_num()`), Latin in code and `.num` cells.
- Dates: Jalali via `fa_date()` (morilog/jalali); storage stays Gregorian.
- Tokens live in `resources/css/app.css` (`:root` light, `.dark` dark); Tailwind exposes them as `bg-surface`, `text-muted`, `border-line`, `badge-l3`, etc. Components: `.card`, `.card-h`, `.btn(-primary|-ghost|-danger|-sm)`, `.badge-*`, `.input`, `.label`, `.alert-*`, `.table`, `.levelbar`, `.page`.
- Theme toggle in the nav; choice in `localStorage.theme`, applied before first paint; dark is the default.
- Level labels (per lesson): not_started «شروع‌نشده», learning «در حال یادگیری», familiar «آشنا», proficient «ماهر», mastered «مسلط» (`MasteryRecord::LEVEL_LABELS`).

## 3. Data Model

| Table | Purpose | Key columns |
|---|---|---|
| `courses` | Catalog entry | `slug` (unique), `title`, `description`, `outcome_statement`, `source_note`, `category`, `category_order` (display-only catalog grouping, §58 — no gating) |
| `lessons` | Topic unit inside a course | `course_id`, `slug` (unique per course), `order`, `title`, `summary`, `content` (markdown), `key_points` json, `common_mistakes` json, `estimated_minutes` |
| `lesson_videos` | 0..n videos per lesson | `lesson_id`, `order`, `title`, `url` |
| `video_views` | This user watched this video to the end | `user_id`, `lesson_video_id` (unique pair), `watched_at` — gates "انجام دادم" alongside `allPracticesPassedBy` (DECISIONS.md §63) |
| `lesson_prerequisites` | Directed edges inside a course | `lesson_id`, `prerequisite_lesson_id` |
| `activities` | Learn (one per lesson) and practice templates | `lesson_id`, `key` (stable per lesson, from content files), `type` learn|practice, `title`, `estimated_minutes`, `payload` json (§4.2) |
| `enrollments` | User × course config | `user_id`, `course_id` (unique pair), `priority`, `daily_time_minutes`, `preferred_time`, `status`, `last_activity_at` |
| `attempts` | One execution of an activity | `activity_id`, `user_id`, `started_at`, `completed_at`, `result_status`, `hint_level`, `evidence` json |
| `mastery_records` | Current state per (user, lesson) | `numeric_mastery` 0–1000, `level`, `last_evaluated_at`, `next_review_due_at` |
| `plan_items` | Unused since DECISIONS §70 (was today's materialized plan) | `user_id`, `enrollment_id`, `activity_id`, `scheduled_for`, `duration_minutes`, `status`, `source`, `reason` |

Removed in v0.3: `learning_items`, `skills`, `skill_dependencies`, `resources`.

### 3.1 Enums

| Domain | Values |
|---|---|
| Enrollment.status | active, paused, archived, maintenance |
| Lesson level | not_started, learning, familiar, proficient, mastered |
| Activity.type | learn, practice |
| Practice form (payload) | mcq, short_answer, coding, explanation, scenario |
| Attempt.result_status | started, completed, correct, correct_with_hint, incorrect, abandoned |
| PlanItem.status | scheduled, completed, skipped |
| PlanItem.source | plan, review, recovery |

## 4. Content Pipeline & AI

### 4.1 Authoring (development time)

```
content/<course-slug>/
  course.json            title, description, outcome_statement, source_note, lessons[]
  lessons/<lesson-slug>.md             lesson text (markdown, Persian, English terms kept)
  lessons/<lesson-slug>.practices.json practices[] (§4.2 payload + key, title, estimated_minutes)
  lessons/<lesson-slug>.review.json    optional review note (gist, hook, points, example, diagram, mistake, connects_to, checks, reflect) — AUTHORING §10
  comparisons.json                     optional «X vs Y» cards (key, title, a, b, rows, when, lessons) — AUTHORING §10.3
```

`course.json` lesson entry: `{slug, title, summary, estimated_minutes, key_points[], common_mistakes[], videos: [{title, url}], prerequisites: [slug] (default: previous lesson)}`.

`php artisan content:import {course-slug}` upserts course by slug, lessons by (course, slug), practices by (lesson, key); removes lessons/practices no longer in the files only with `--prune`. Attempts and mastery reference ids that survive re-import.

Authoring workflow: owner drops materials (video + subtitle, docs, book excerpts) → Claude writes the files (Gemini may draft; Claude reviews) → import → commit.

### 4.2 Practice payload

```json
{
  "form": "coding",
  "prompt": "...",
  "options": ["..."], "correct_option": 1,      // mcq only
  "expected_outcome": "...",
  "hints": ["...", "..."],
  "rubric": "...",
  "difficulty": "intro|core|stretch"
}
```

Learn activity payload: `{}` (the lesson itself is the content).

### 4.3 Runtime AI: one call

| Call | When | Input | Output |
|---|---|---|---|
| `evaluate_response` | Non-mcq practice submitted | prompt, rubric, expected_outcome, learner response, hint_level | `{verdict: correct|partial|incorrect, feedback}` (Persian; no score; incorrect → no answer reveal) |

A failed call never mutates state; the learner can retry.

## 5. Mastery & Remediation

Contract unchanged: `MasteryService::applyAttempt(Attempt)` is the only writer; numbers in DECISIONS.md §3–4 apply per lesson. Course progress = count of lessons per level.

## 6. Reviews

`ReviewQueue` — DECISIONS.md §77 (replaces §70's review part): due lessons (active enrollments, oldest first, 10 a day, interleaved by section), one card each and no AI call: an unanswered authored MCQ, else now and then a comparison card, else the review note's question for the lesson's stage (recall/why/apply/scenario), else its key points. Self-rated cards: «یادم نبود» → stage 1, «با زحمت» → same, «راحت» → next; stage intervals 1/3/7/21 days (`mastery_records.review_stage`). The notebook (`/notebook`) lists the notes of finished lessons. There is no daily plan.

## 7. Lifecycle

Enrolling is one click. A lesson's review comes due from `mastery_records.next_review_due_at` (§3); enrollments with status paused/archived are skipped by the review queue.

## 8. Build Sequence (v0.3)

1. Schema + models for courses/lessons/enrollments; importer; sample course fixture; catalog + enroll + course page + lesson page (tabs).
2. Import the first real course (Advanced Python) from the owner's materials.
3. Session: learn → practice → evaluate (rule + Gemini) → hints → feedback; attempts.
4. MasteryService + level display + course progress.
5. ReviewQueue + Home (DECISIONS §70; was Planner + week view).
7. Use it for a week; tune.

## Appendix — System Map

| Layer | Objects | Question answered |
|---|---|---|
| Catalog | Course, Lesson, Video, Practice | What can I learn, and how is it taught? |
| Intent | Enrollment | What am I learning now, how much per day? |
| Execution | Attempts | What did I do? |
| State | MasteryRecords (per lesson) | Where am I? |
| Reviews | ReviewQueue over MasteryRecords | What should I refresh today? |

When in doubt, prioritize the loop: Activity → Evidence → Mastery → Next Action.

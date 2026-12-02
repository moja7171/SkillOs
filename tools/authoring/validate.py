#!/usr/bin/env python3
"""Validate a course's content files before `php artisan content:import`.

    python3 tools/authoring/validate.py python-deep-dive-1

Checks the things the importer rejects (2 hints, MCQ shape, required fields) plus the
house rules this project uses (rubric ↔ correct_option, no stub lessons, balanced code
fences, no Persian inside code blocks, key points present), and the review notebook
files (`<lesson>.review.json`, `comparisons.json` — DECISIONS.md §77, AUTHORING §10).
"""
import glob
import json
import os
import re
import sys

FORMS = {'mcq', 'short_answer', 'coding', 'explanation', 'scenario'}
DIFF = {'intro', 'core', 'stretch'}
REQUIRED = ['key', 'title', 'form', 'difficulty', 'estimated_minutes', 'prompt', 'expected_outcome', 'hints', 'rubric']
PERSIAN = re.compile(r'[؀-ۿ]')

# Review notes (DECISIONS.md §77): one check per stage, stage order = level order.
CHECK_LEVELS = ['recall', 'why', 'apply', 'scenario']
NOTE_KEYS = {'gist', 'hook', 'points', 'example', 'diagram', 'mistake', 'connects_to', 'checks', 'reflect'}
NOTE_WORD_LIMIT = 120  # «حداکثر حدود ۱۲۰ کلمه»: warn only past NOTE_WORD_LIMIT + 10
SVG_FORBIDDEN = re.compile(r'<\s*(script|foreignObject|iframe|image|use)\b|\son\w+\s*=|javascript:|href\s*=', re.I)


def words(text):
    """Word count of a note field, ignoring Markdown marks (`code`, **bold**, ==highlight==)."""
    return len(re.sub(r'[`*=]', ' ', text).split())


def check_svg(svg, where, problems):
    svg = svg.strip()
    if not (svg.startswith('<svg') and svg.endswith('</svg>')):
        problems.append(f'{where}: diagram must be one <svg>…</svg> element')
    if SVG_FORBIDDEN.search(svg):
        problems.append(f'{where}: diagram may not contain scripts, event handlers, links, <image> or <use>')
    if 'viewBox' not in svg:
        problems.append(f'{where}: diagram needs a viewBox (it is scaled to the page width)')
    if 'aria-label' not in svg:
        problems.append(f'{where}: diagram needs role="img" and an aria-label describing it')
    if re.search(r'(fill|stroke)\s*=\s*"#', svg):
        problems.append(f'{where}: diagram colours come from classes (box, line, accent, new, muted), not hex values — they must work in both themes')


def check_review_note(root, s, slugs, problems, warnings):
    """Validate lessons/<s>.review.json; returns True when the file exists."""
    path = os.path.join(root, 'lessons', f'{s}.review.json')
    if not os.path.exists(path):
        return False
    try:
        note = json.load(open(path, encoding='utf-8'))
    except json.JSONDecodeError as e:
        problems.append(f'{s}: review note JSON invalid: {e}')
        return True
    if not isinstance(note, dict):
        problems.append(f'{s}: review note must be an object')
        return True
    for k in sorted(set(note) - NOTE_KEYS):
        problems.append(f'{s}: review note has unknown field "{k}"')
    for k in ['gist', 'hook', 'mistake', 'reflect']:
        if not isinstance(note.get(k), str) or not note[k].strip():
            problems.append(f'{s}: review note needs a non-empty "{k}"')
    if isinstance(note.get('hook'), str) and not 1 <= words(note['hook']) <= 4:
        problems.append(f'{s}: hook should be two or three words (has {words(note["hook"])})')
    points = note.get('points')
    if not (isinstance(points, list) and len(points) == 3 and all(isinstance(p, str) and p.strip() for p in points)):
        problems.append(f'{s}: review note needs exactly 3 "points"')
        points = []
    example = note.get('example')
    if not (isinstance(example, dict) and (example.get('video') or example.get('analogy'))):
        problems.append(f'{s}: "example" must be {{"video": …, "analogy": …}}')
        example = {}
    else:
        for k in set(example) - {'video', 'analogy'}:
            problems.append(f'{s}: example has unknown field "{k}"')
        if not (example.get('video') and example.get('analogy')):
            warnings.append(f'{s}: example should carry both the video\'s own example and an everyday analogy')
    if note.get('diagram') is not None:
        if isinstance(note['diagram'], str):
            check_svg(note['diagram'], s, problems)
        else:
            problems.append(f'{s}: diagram must be an SVG string')
    links = note.get('connects_to', [])
    if not isinstance(links, list):
        problems.append(f'{s}: connects_to must be a list')
        links = []
    for link in links:
        if not (isinstance(link, dict) and link.get('lesson') and link.get('why')):
            problems.append(f'{s}: each connects_to entry needs "lesson" and "why"')
        elif link['lesson'] not in slugs:
            problems.append(f'{s}: connects_to unknown lesson "{link["lesson"]}"')
        elif link['lesson'] == s:
            problems.append(f'{s}: connects_to points at itself')
    checks = note.get('checks')
    if not isinstance(checks, list):
        problems.append(f'{s}: review note needs "checks"')
        checks = []
    for c in checks:
        if not (isinstance(c, dict) and c.get('q') and c.get('a') and c.get('level') in CHECK_LEVELS):
            problems.append(f'{s}: each check needs "q", "a" and a level in {CHECK_LEVELS}')
    levels = [c.get('level') for c in checks if isinstance(c, dict)]
    if levels[:4] != CHECK_LEVELS:
        problems.append(f'{s}: checks must start with one question per level, in order {CHECK_LEVELS} (got {levels[:4]})')
    if len(checks) > 8:
        problems.append(f'{s}: at most 8 checks (4 + an optional second question for some levels)')
    total = sum(words(t) for t in [note.get('gist') or '', note.get('mistake') or '', example.get('video') or '', example.get('analogy') or ''] + list(points))
    if total > NOTE_WORD_LIMIT + 10:
        warnings.append(f'{s}: gist + points + example + mistake is {total} words (keep it around {NOTE_WORD_LIMIT})')
    return True


def check_comparisons(root, slugs, problems):
    path = os.path.join(root, 'comparisons.json')
    if not os.path.exists(path):
        return 0
    try:
        pairs = json.load(open(path, encoding='utf-8'))
    except json.JSONDecodeError as e:
        problems.append(f'comparisons.json invalid: {e}')
        return 0
    if not isinstance(pairs, list):
        problems.append('comparisons.json must be a list')
        return 0
    keys = []
    for i, c in enumerate(pairs):
        k = c.get('key') if isinstance(c, dict) else None
        where = f'comparisons/{k or i}'
        if not isinstance(c, dict):
            problems.append(f'{where}: must be an object'); continue
        keys.append(k)
        if not (k and re.fullmatch(r'[a-z0-9]+(-[a-z0-9]+)*', k)):
            problems.append(f'{where}: needs a kebab-case "key"')
        for f in ['title', 'a', 'b']:
            if not (isinstance(c.get(f), str) and c[f].strip()):
                problems.append(f'{where}: needs "{f}"')
        rows = c.get('rows')
        if not (isinstance(rows, list) and 2 <= len(rows) <= 6 and all(isinstance(r, dict) and r.get('label') and r.get('a') and r.get('b') for r in rows)):
            problems.append(f'{where}: needs 2–6 "rows" of {{label, a, b}}')
        when = c.get('when')
        if not (isinstance(when, dict) and when.get('a') and when.get('b')):
            problems.append(f'{where}: needs "when": {{"a": …, "b": …}} (when to pick which)')
        lessons = c.get('lessons')
        if not (isinstance(lessons, list) and lessons):
            problems.append(f'{where}: needs the related "lessons" (all of them must be done before the card shows up in a review)')
        else:
            for l in lessons:
                if l not in slugs:
                    problems.append(f'{where}: unknown lesson "{l}"')
        for f in set(c) - {'key', 'title', 'a', 'b', 'rows', 'when', 'lessons'}:
            problems.append(f'{where}: unknown field "{f}"')
    if len(keys) != len(set(keys)):
        problems.append('comparisons.json: duplicate keys')
    return len(pairs)


def check_mcq_tells(root, slugs, warnings):
    """Warn when MCQs give the answer away by shape: the correct option is usually the longest, or sits in one slot.

    Random guessing gives 25% for both; the thresholds leave room for chance on small courses.
    """
    total = longest = 0
    slots = [0, 0, 0, 0]
    for s in slugs:
        pj = os.path.join(root, 'lessons', f'{s}.practices.json')
        if not os.path.exists(pj):
            continue
        try:
            practices = json.load(open(pj, encoding='utf-8'))
        except json.JSONDecodeError:
            continue
        for p in practices:
            opts = p.get('options') or []
            c = p.get('correct_option')
            if p.get('form') != 'mcq' or len(opts) != 4 or not isinstance(c, int) or not 0 <= c <= 3:
                continue
            total += 1
            slots[c] += 1
            lens = [len(o) for o in opts]
            if lens[c] == max(lens) and lens.count(max(lens)) == 1:
                longest += 1
    if total < 12:
        return
    if longest / total > 0.40:
        warnings.append(f'mcq tell: the correct option is the strictly longest in {longest}/{total} MCQs ({longest * 100 // total}%, chance ≈ 25%) — make wrong options as long and specific as the right one')
    if max(slots) / total > 0.35:
        warnings.append(f'mcq tell: correct_option distribution {slots} is lopsided — spread the right answer evenly over the 4 slots')


def main():
    slug = sys.argv[1] if len(sys.argv) > 1 else 'python-deep-dive-1'
    root = os.path.join(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), 'content', slug)
    problems = []
    warnings = []
    course = json.load(open(os.path.join(root, 'course.json'), encoding='utf-8'))
    slugs = [l['slug'] for l in course['lessons']]
    if len(slugs) != len(set(slugs)):
        problems.append('duplicate lesson slugs in course.json')

    notes = 0
    for l in course['lessons']:
        s = l['slug']
        notes += check_review_note(root, s, slugs, problems, warnings)
        md = os.path.join(root, 'lessons', f'{s}.md')
        pj = os.path.join(root, 'lessons', f'{s}.practices.json')
        if not os.path.exists(md):
            problems.append(f'{s}: missing {s}.md'); continue
        text = open(md, encoding='utf-8').read()
        if len(text) < 500:
            problems.append(f'{s}: lesson text is a stub ({len(text)} bytes)')
        if text.count('```') % 2:
            problems.append(f'{s}: unbalanced code fences')
        for block in re.findall(r'```[^\n]*\n(.*?)```', text, re.S):
            if PERSIAN.search(block):
                warnings.append(f'{s}: Persian text inside a code block (write code comments in English; mixed-script lines render badly)')
                break
        if not l.get('key_points'):
            problems.append(f'{s}: no key_points in course.json')
        if l['slug'] != 'course-overview' and not os.path.exists(pj):
            problems.append(f'{s}: missing practices file')
        if os.path.exists(pj):
            try:
                practices = json.load(open(pj, encoding='utf-8'))
            except json.JSONDecodeError as e:
                problems.append(f'{s}: practices JSON invalid: {e}'); continue
            keys = [p.get('key') for p in practices]
            if len(keys) != len(set(keys)):
                problems.append(f'{s}: duplicate practice keys')
            for p in practices:
                k = p.get('key', '?')
                for r in REQUIRED:
                    if r not in p:
                        problems.append(f'{s}/{k}: missing {r}')
                if p.get('form') not in FORMS:
                    problems.append(f'{s}/{k}: bad form {p.get("form")}')
                if p.get('difficulty') not in DIFF:
                    problems.append(f'{s}/{k}: bad difficulty')
                if len(p.get('hints', [])) != 2:
                    problems.append(f'{s}/{k}: needs exactly 2 hints')
                if not 1 <= int(p.get('estimated_minutes', 0)) <= 10:
                    problems.append(f'{s}/{k}: estimated_minutes out of 1–10')
                if p.get('form') == 'mcq':
                    opts = p.get('options', [])
                    if len(opts) != 4 or len(set(opts)) != 4:
                        problems.append(f'{s}/{k}: mcq needs 4 distinct options')
                    if not (isinstance(p.get('correct_option'), int) and 0 <= p['correct_option'] <= 3):
                        problems.append(f'{s}/{k}: correct_option must be 0–3')
                    m = re.search(r'option (\d)', p.get('rubric', ''))
                    if not m or int(m.group(1)) != p.get('correct_option'):
                        problems.append(f'{s}/{k}: rubric must say "Correct only if option {p.get("correct_option")} is selected."')
    check_mcq_tells(root, slugs, warnings)
    comparisons = check_comparisons(root, slugs, problems)
    extra = {os.path.basename(f)[:-3] for f in glob.glob(os.path.join(root, 'lessons', '*.md')) if not f.endswith('.en.md')} - set(slugs)
    if extra:
        problems.append(f'lesson files not in course.json: {sorted(extra)}')
    stray = {os.path.basename(f)[:-len('.review.json')] for f in glob.glob(os.path.join(root, 'lessons', '*.review.json'))} - set(slugs)
    if stray:
        problems.append(f'review notes not in course.json: {sorted(stray)}')

    for w in warnings:
        print('!', w)
    for p in problems:
        print('✗', p)
    print(f'{len(course["lessons"])} lessons checked ({notes} review notes, {comparisons} comparisons) — {len(warnings)} warning(s), {"OK" if not problems else str(len(problems)) + " problem(s)"}')
    sys.exit(1 if problems else 0)


if __name__ == '__main__':
    main()

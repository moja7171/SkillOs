# SkillOS

A personal learning OS: authored courses → lessons (video + rewritten text + practices) → learn / practice / AI feedback → spaced review queue. Persian UI, RTL, Jalali dates. Built for one person plus a couple of friends.

Product docs live in `docs/` — `PRD.md`, `DESIGN.md`, `DECISIONS.md` (algorithms and numbers), `STORIES.md` (build tracker), and **`AUTHORING.md` — the manual for writing lessons; read it before touching `content/`**.

## Local setup

Needs a MySQL (or MariaDB) server — the quickest way, if you have Docker:

```sh
docker run -d --name skillos-mysql -p 3306:3306 \
  -e MYSQL_DATABASE=skillos -e MYSQL_USER=skillos -e MYSQL_PASSWORD=skillos -e MYSQL_ROOT_PASSWORD=root \
  mysql:8
```

Then:

```sh
composer install
cp .env.example .env && php artisan key:generate   # DB_* already points at the container above
php artisan migrate
php artisan content:import sample-course     # demo course
npm install --registry=https://registry.npmjs.org/ && npm run build
php artisan serve
```

No server handy, or don't want one? SQLite still works — `touch database/database.sqlite`, set `DB_CONNECTION=sqlite` and `DB_DATABASE=database/database.sqlite` in `.env`, skip the `docker run` step, everything else is the same.

Set `GEMINI_API_KEY` in `.env` (Google AI Studio, free tier). Gemini is used for one thing only: grading open practice answers. Without a key, MCQ practices still work and open answers show a retry message.

Tests: `php artisan test --compact`.

## Authoring a course

Content is files, not a UI:

```
content/<course-slug>/
  course.json                          title, description, outcome_statement, source_note, lessons[]
  lessons/<lesson-slug>.md             rewritten lesson text (Markdown; Persian, English terms kept)
  lessons/<lesson-slug>.practices.json practices[] with key, form, prompt, hints[2], expected_outcome, rubric, difficulty
```

See `docs/AUTHORING.md` for the full workflow and style rules, `content/sample-course/` for the shape, and `tools/authoring/` for the helper scripts (`vtt2txt.py`, `srt2vtt.py`, `nbdump.py`, `validate.py`). Then:

```sh
php artisan content:import <course-slug>          # upsert by slug/key — learner progress survives edits
php artisan content:import <course-slug> --prune  # also delete lessons/practices removed from the files
```

## Deploying

Two paths, depending on whether you have git access to the host's cPanel account. Both end up running the same artisan commands; the git path just automates the trigger.

### Git-based deploy (cPanel Git Version Control) — use this when you have it

One-time setup on your machine:

```sh
git worktree add ~/skillos-deploy-worktree -b deploy   # from a commit that already has this README section
cd ~/skillos-deploy-worktree
composer install --no-dev --optimize-autoloader --no-interaction
git add -Af vendor && git commit -m "Deploy branch: initial vendor/"
# then add .cpanel.yml and public/deploy.php (see below) and commit those too
git push -u origin deploy
```

- **`.cpanel.yml`** (deploy branch only — not on `main`) tells cPanel's Git Version Control what to do after every pull:
  ```yaml
  deployment:
    tasks:
      - export DEPLOYPATH=/home/USER/skillos.your-domain.tld/
      - /bin/cp -R * $DEPLOYPATH
      - curl -kfsS --connect-to skillos.your-domain.tld:443:127.0.0.1:443 https://skillos.your-domain.tld/deploy.php
  ```
  No `|| true` here on purpose — a real failure (wrong loopback port, TLS/SNI mismatch, …) should show up as a failed task in cPanel's own deployment log instead of being silently swallowed. `-f` makes curl return non-zero on an HTTP error status so that failure is actually visible.
- **`public/deploy.php`** (deploy branch only) is the file that curl hits: it bootstraps Laravel directly (no routing/CSRF involved) and runs `migrate --force`, `storage:link`, `content:import --prune` for every course under `content/`, then `config:cache`/`route:cache`/`view:cache`. Guarded so it only runs for the internal `127.0.0.1` curl above, or with `?token=` matching `DEPLOY_TOKEN` in `.env` (a manual fallback if the internal trigger ever needs checking by hand). Every invocation — rejected or not — also appends its full output to `storage/logs/deploy-hook.log`, independent of whether the triggering curl itself succeeded; read it with `/_ops/deploy-log?token=T` to confirm a deploy's migrate/import step actually ran, without needing SSH.

On the cPanel side (once): **Git Version Control** → clone `https://github.com/…/SkillOs.git`, branch `deploy`, repository path `/home/USER/skillos.your-domain.tld` (same as `DEPLOYPATH` above). Create the subdomain first with **Document Root** = `.../skillos.your-domain.tld/public` (standard Laravel-on-shared-hosting layout — the app itself lives one level above the document root). Create `skillos.your-domain.tld/.env` by hand the first time (from `.env.production.example`; `database/`, `storage/` and `.env` are gitignored on every branch, so they're never touched by a pull).

Every later update:

```sh
tools/deploy-push.sh              # merges main into the deploy worktree, refreshes vendor/, pushes
```

Then click **"Update from Remote"** (or **"Deploy HEAD Commit"**) in cPanel's Git Version Control screen for this repo — that's the whole update path; `deploy.php` re-runs the migrate/import/cache steps automatically via `.cpanel.yml`. **Always check `/_ops/deploy-log?token=T` afterward** to confirm it actually ran (the hook failed silently at least once before the fix above) — if it's stale or missing, fall back to hitting `/_ops/migrate` and `/_ops/import` by hand.

### Manual zip upload (no git access to the host)

The host only needs PHP 8.3+ with `pdo_mysql` (or `pdo_sqlite` if you're using SQLite instead), `mbstring`, `openssl`, `fileinfo` and a file manager. No Node, no Composer, no queue worker on the host (one cron job is needed only for the nightly review reminder, see «Cron» below): the release zip is built on your machine and every deploy step runs over HTTP via `/_ops/…`.

1. **Build the bundle** (from a committed tree): `tools/build-release.sh` → `release/skillos-<date>-<sha>.zip` containing `skillos/` (the app with `vendor/`) and `public_html/` (the web root).
2. **Upload + extract** the zip in the host's file manager into your home directory, so you get `~/skillos/` next to `~/public_html/`. If the host gives you only `public_html`, extract there instead: `public_html/skillos/` is denied by its `.htaccess` and the front controller finds it.
3. **Create a MySQL database + user** in cPanel's "MySQL Databases" tool (SQLite needs no such step — skip if using it instead).
4. **Create `skillos/.env`** from `skillos/.env.production.example`: `APP_URL`, `APP_KEY` (run `php artisan key:generate --show` locally and paste), the `DB_*` values from the database you just created, `GEMINI_API_KEY`, a long random `OPS_TOKEN`, optionally `REGISTRATION_CODE`, and `MEDIA_BASE_URL` (see below). Make sure `skillos/storage` and `skillos/bootstrap/cache` are writable (usually already, PHP runs as your user; `skillos/database` only matters for SQLite).
5. In the browser, with `T` = your `OPS_TOKEN`:
   - `https://your-domain/_ops/status?token=T` — sanity check (PHP version, DB connection, writable dirs, courses found)
   - `https://your-domain/_ops/update?token=T` — the one-stop deploy step: runs migrate, then imports every course under `content/` except `sample-course` (`&slug=x` to import just one; pruning removed lessons is on by default here, pass `&prune=0` to disable), then caches config/routes/views. This is `/_ops/migrate` + `/_ops/import` + `/_ops/optimize` combined into a single request — use this instead of hitting the three separately.
   - `https://your-domain/_ops/delete-course?token=T&slug=x` — permanently removes a course and everything under it (there's no other way to remove a course on a host with no shell access; `slug` is required, no bulk form)
   - `https://your-domain/_ops/deploy-log?token=T` — tail of `storage/logs/deploy-hook.log` (only relevant on the git-based path above; nothing writes it here)
   - Need the three steps separately (e.g. to import one course without re-migrating or re-caching)? `/_ops/migrate`, `/_ops/import` (`&prune=1` to delete removed lessons — off by default here, unlike `/_ops/update`), and `/_ops/optimize` still work individually; `/_ops/clear` drops the caches if something looks stale.
6. Register the first account at `/register` (with the invite code if you set one).

Every later update: `tools/build-release.sh`, upload + extract over the previous release (the zip never contains `.env`, `database/` or `storage/`, so nothing is lost), then hit `/_ops/update`. Content-only updates can skip the zip: upload the changed `content/<course>/` files into `skillos/content/` and hit `/_ops/update` (or just `/_ops/import` if you don't need the migrate/cache steps too).

### Nightly review reminder: VAPID keys and cron (DECISIONS.md §78)

The phone reminder needs two things on the host, once.

**1. VAPID keys in `.env`.** On your machine: `php artisan webpush:vapid --show`, then put the printed values in the host's `.env`:

```
VAPID_SUBJECT=mailto:you@your-domain
VAPID_PUBLIC_KEY=…
VAPID_PRIVATE_KEY=…
WEBPUSH_PROXY=            # optional: http(s)://host:port if the server cannot reach FCM/Apple/Mozilla directly
```

Never change these keys afterwards: every phone that turned notifications on would have to turn them on again. Clear the config cache after editing `.env` (`/_ops/optimize?token=T`, or the next deploy does it).

**2. Cron.** The scheduler runs everything in-process (`Schedule::call`), because this host disables `proc_open`; it only needs one cron entry that calls Laravel every minute. In cPanel: **Advanced → Cron Jobs → Add New Cron Job**

- Common Settings: **Once Per Minute (`* * * * *`)**
- Command (git-based layout, app in `~/skillos.your-domain.tld`; adjust the PHP path to the version cPanel shows in *MultiPHP Manager*, e.g. `/opt/cpanel/ea-php84/root/usr/bin/php`):

  ```
  /opt/cpanel/ea-php84/root/usr/bin/php /home/USER/skillos.your-domain.tld/artisan schedule:run >> /dev/null 2>&1
  ```

  (Zip layout: `…/php /home/USER/skillos/artisan schedule:run >> /dev/null 2>&1`. If you don't know the PHP path, `/usr/local/bin/php` is cPanel's default CLI PHP — check `/_ops/status` shows the same PHP version the site uses.)

**Check it:** `https://your-domain/_ops/health?token=T` shows when the scheduler last ran (`cron: ok — last run 20s ago`; `NEVER RAN` / `STALE` means the cron job is missing or failing), whether the VAPID keys are set and valid, the push proxy, how many phones are subscribed and when the last reminder went out. Add `&push=you@your-domain` (or `&push=admins`) to send a test alert to that account's phones and see each push service's answer (`accepted`, or the reason it failed — a timeout usually means the host can't reach the push service: set `WEBPUSH_PROXY`).

**On the phone (Android, Chrome):** open the site, **⋮ → Add to Home screen** (or the «نصب» banner), open the installed app, Profile → «یادآوری مرور» → turn on «اعلان روی همین گوشی». If subscribing fails, try once with a VPN: some Iranian networks block the push service, and once subscribed it keeps working.

### Videos that stay on your own machine

Course media is never in the bundle. With `MEDIA_BASE_URL=http://localhost:8765` in the host's `.env`, lesson pages render video/subtitle/file URLs pointing at **the viewer's own machine**, and browsers treat `http://localhost` as a secure origin so an https site may load from it. Run this on the machine that has the `course/` folder:

```sh
python3 tools/media-server.py          # serves ./course at http://localhost:8765 with Range + CORS
```

Leave it running while you study; `--root`/`--port` change the folder/port, `--bind 0.0.0.0` exposes it to your LAN (then use the machine's LAN IP as `MEDIA_BASE_URL`). Leave `MEDIA_BASE_URL` empty when the media is uploaded to the host under `public_html/media/<course>/` instead.

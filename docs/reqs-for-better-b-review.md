# What a better part B needs

Reviewed and extended 2026-11-27, after part B of [plans/2026-11-27-package-review-and-redesign.md](plans/2026-11-27-package-review-and-redesign.md) ran on a machine without most of this. What B produced under those limits, and what it could not check, is in part 4 of [code-reviews/2026-11-27-package-structure-review.md](code-reviews/2026-11-27-package-structure-review.md). "Checked" below means checked on that machine on 2026-11-27.

**Status (2026-12-01, later the same day): the re-run is done.** Results: [code-reviews/2026-12-01-package-review-round-2.md](code-reviews/2026-12-01-package-review-round-2.md); what could still not be tested is in its section "Not tested, and why". The rest of this file is the record of what the run was given.

**Status (2026-12-01): environment ready for the re-run.** Every blocking item is in place and was checked on 2026-12-01. Deferred on purpose: failure injection by proxy and container stop/start. See "Environment as of 2026-12-01" directly below; the original requirements list follows it, each item annotated with its current state.

## Environment as of 2026-12-01

Credentials are not in this file. They are in `apps/reference/.env` (ODK and MySQL), which the run may read and edit.

| What | State |
| --- | --- |
| ODK Central | Local Docker stack at `/data/projects/central`, served at `https://central.test:8443`. Version v2026.3.1, the same as Groundswell staging. All containers healthy, Enketo included. The certificate is trusted by the system, so PHP connects without disabling TLS verification. A login from `php artisan tinker` in the reference app returned 200. The whole stack is throwaway and will be reset after the review. |
| Central data | Project 1 ("Test RWUA") holds scrubbed, anonymised Groundswell data, loaded with `/data/projects/groundswell-odk-pull-pusher`. Forms: `farm-registration-test-form` (21 fields, 19 submissions), `global-indicators-test-form` (453 fields, 3 repeats, 394 submissions; the crop repeat has 532 rows), `womens-form-test-form` (204 fields, 393 submissions). Entity list `Farm_Summary` has 388 entities and is attached to the two larger forms as `Farm_Summary.csv`. Project 1 has no app users. Submission media is missing: the photo/signature attachments are listed but have `exists: false`. The scrub produced a dummy `sig.jpg` that can be uploaded through the REST attachment endpoint, which also covers the late-attachment case. Every form has a single version, so there is no version history. |
| Source workbooks | Central does not keep the xlsx (`GET …/forms/<id>.xlsx` returns 404). The workbooks are in `groundswell-odk-pull-pusher/odk_form_reference_files/`: `rwua_testing/` matches the forms on Central; `rwua_live/` holds the live versions, usable as a v1 → v2 replace. `Farm_Summary_shape.csv` is the entity file shape. A filled-in team translation file is still missing. |
| MySQL | User `odktest@localhost` has `ALL` on `odk_link%`.*. Create, drop and recreate were checked, including `odk_link_test_N` names for Pest `--parallel`. Databases in use: `odk_link_reference` (reference app, migrations already run), `odk_link_groundswell` and `odk_link_groundswell_test` (Groundswell app). `odk_link` exists, is empty and is spare. |
| Reference app | `apps/reference/.env` is set up: MySQL, `QUEUE_CONNECTION=database`, `ODK_URL`/`ODK_USERNAME`/`ODK_PASSWORD`. `ODK_PLATFORM_PROJECT_ID` is not set yet; the run decides it. Served by Valet at `http://reference.test` (HTTP, no TLS). This is the URL the Enketo return route redirects to. |
| Groundswell app | Checkout at `/data/sites/groundswell_platform` on `dev`, submodules initialised (`packages/filament-odk-link`, `filament-team-management`, `groundswell_monitor`, `laravel-shiny-loader`). Its `.env` uses `odk_link_groundswell`, and `odk_link_groundswell_test` for tests. |
| Browser | A Playwright MCP server is configured in Claude Code and connected. Use it for the admin UI click-through and the Enketo edit step. Two browser contexts give two concurrent admins. |
| Tools | PHP 8.4, Composer 2.11, Node 24, Chrome, Valet, Docker (no `sudo` needed), `python3-openpyxl`, `pcov` (loaded in PHP 8.4, so `composer test-coverage` can run). |

**Permissions** (in the user's gitignored `.claude/settings.local.json`, apply only in this repo):

- Read, Edit and Write any `.env*` file in the repo.
- Write and Edit in `apps/reference/database/migrations-scratch/`. This folder is gitignored except for `.gitkeep` and is meant for throwaway migrations. Run them with `php artisan migrate --path=database/migrations-scratch`.
- Bash: `php artisan migrate` (with any arguments and all `migrate:*` subcommands), `db:wipe`, `queue:work`, `schedule:run`, `tinker --execute`, `odk*`. Run artisan as `cd apps/reference` then `php artisan …`; `php apps/reference/artisan …` does not match the rules. Interactive tinker does not work, so use `--execute`. Start `queue:work` with `--stop-when-empty` or `--once`, or run it in the background. Start several workers to reproduce the races.

**Agreed ground rules for the run**

- Work on `package-review-and-redesign` in this checkout. Git worktrees are allowed for parallel runs, and `composer install` is allowed for fresh `vendor/` folders.
- Synthetic template workbooks may be built, both the feature-complete one and the invalid ones.
- Scratch migrations and seeder changes (extra users, a second team, database notifications in the reference panel) are throwaway for the review. Real migrations and seeders will be written afterwards from the results and the design decisions.
- **Nothing derived from the Groundswell datasets is committed.** Claude may read the forms, submissions and recorded Central responses, but the forms, fixtures and recorded payloads stay out of the repository. Save recordings to `apps/reference/storage/app/private/e2e-recordings/`, which is gitignored by Laravel's `storage/app/.gitignore`. Committed tests, including the skipped steps in `packages/odk-link-core/tests/Unit/Scenarios/`, use synthetic forms and payloads only; the recordings are used to make those synthetic payloads match the real shapes.

## Design decisions answered (2026-12-01)

From section 9 of [plans/2026-11-27-target-design.md](plans/2026-11-27-target-design.md). They decide what "correct" means in several scenario steps.

- **D8:** SQLite is not a supported production database. MySQL only. SQLite is at most a convenience for tests, and MySQL-only features (`json_keys`) are acceptable in the core.
- **D12:** A submission rejected on Central is soft-deleted or marked as rejected on the platform, not removed. A submission deleted on Central is also deleted on the platform.
- **D20:** Submission editing is wanted. Enketo is the current route, but it may now be superseded by ODK Web Forms. The run should check what Central v2026.3.1 offers for editing (Enketo vs Web Forms, and the redirect back to the app) before designing the return route.
- **D21:** Both modes. Simple projects use one shared app user per owner. Projects with stricter security needs use one app user per enumerator.
- **D24:** Scale target: most projects collect about 1,000–2,000 submissions in total across 1–5 forms over their lifetime. The volume-load test (review P25) should use about 2,000 submissions on one form, with 5,000 as a stress case.

## Original requirements, with status

**Blocking the end-to-end scenario (B3)**

*   **Container runtime.** *Done:* Docker runs Central locally. Originally: neither Docker nor Podman was installed, so a real ODK Central (its own compose stack: Postgres, Enketo, pyxform, nginx) couldn't be started, and B3 fell back to faked HTTP responses.
*   **A reachable ODK Central with throwaway credentials.** *Done:* local stack, admin account. Originally needed a platform account that can create projects, since creating a `Team` creates a Central project.
    *   Same Central version as Groundswell staging. *Done:* both v2026.3.1.
    *   How the app reaches a local Central over TLS. *Done:* the certificate is trusted by the system and PHP.
    *   For the Enketo edit step, Central must be able to redirect the browser back to the reference app. *Done:* `http://reference.test`. See D20 on Web Forms.
*   **A way to give the app its ODK settings.** *Done:* `.env` permissions granted and the ODK settings written. `ODK_PLATFORM_PROJECT_ID` is still open, and `APP_TIMEZONE` is unset (so UTC).
*   **MySQL for the reference app.** *Done.* Why it matters:
    *   The XLSForm workbook export uses `json_keys`, which is MySQL-only, so form generation can't run on SQLite at all.
    *   Migrations `016`, `018` and `027` pass on SQLite and fail on MySQL.
    *   Unique indexes with NULLs and JSON queries are where several hotfixes came from; SQLite tests can hide those.
    *   Foreign-key behaviour on delete differs (review U7, P17).
*   **A schema that can deploy at all.** *Done:* scratch migrations are allowed. On a fresh database the core cannot complete a draft deploy, because code uses columns no core migration creates (review F9, P7). The Groundswell app's migrations can also be read at `/data/sites/groundswell_platform`.
*   **A queue worker and scheduler that can run.** *Done:* `queue:work` and `schedule:run` are allowed, with `QUEUE_CONNECTION=database`. Import, build, deploy and polling are all queued chains. More than one worker is needed to reproduce the races (choice-list import vs workbook import, duplicate deploys, overlapping polls).
*   **Permission to drive the app from the command line.** *Done:* `tinker --execute` is allowed. The post-publish half has no UI in this repo: publish, poll, export and submission edit can only be reached through tinker or small scripts.

**Making results more realistic**

*   **A way to submit data to Central without a phone.** *Available:* Central's REST submission endpoint (admin account) and Enketo. Also needed and possible through the same endpoints: editing and deleting a submission on Central, rejecting one (review state), and attaching media, including attaching it _after_ the submission to reproduce the late-attachment case.
*   **A way to make Central misbehave on demand.** *Deferred (2026-12-01):* there is no proxy installed (toxiproxy or mitmproxy) and no permission to stop and start the Central containers. The run can still invalidate the platform session (`DELETE /v1/sessions/<token>`) to test token recovery. 503s, latency and a stopped Central stay predictions.
*   **A script that loads volume.** *Available:* REST submission endpoint, scale set by D24. Needed to test whether the second poll is cheap (review P25).
*   **Realistic fixtures.** *Partly available:* the Groundswell workbooks (see Source workbooks above) and `Farm_Summary_shape.csv`. Still missing: a filled-in team translation file. The repo's `valid-form.xlsx` is too small to hit the same-named-list and multi-module cases. The Groundswell app has `replace-xlsform-v1/v2.xlsx`, which would be a good start.
    *   For the post-publish scenario the template must also contain: an integer whose valid answer is 0, a `select_multiple` with a list, a `select_multiple … or_other`, a `select_one_from_file` backed by a dataset, a geopoint, an image, and a repeat with a nested repeat. *Approved:* build a synthetic one if no real template has all of these.
    *   Invalid workbooks for the admin UI: no `survey` sheet, an empty sheet, an untagged language column, a language the platform does not know, a non-xlsx file. *Approved:* build them.
*   **A local checkout of `groundswell_platform`.** *Done:* `/data/sites/groundswell_platform`, with submodules and its own MySQL databases. Its suite contains package-behaviour tests (`ReplaceXlsformKeepsTeamVersionsTest`, `DeployJobGuardsTest`, `TranslationExportScopeTest`).
*   **An anonymised copy of the staging database.** *Not available:* SQL dumps were found but their anonymisation was uncertain, so they were removed. Real data shapes (duplicate entries, emptied versions, stuck counters, how often same-named lists and NULL cascade filters occur; target-design D6 and D7) stay inferred from the code and the scrubbed Central data.
*   **A browser I can drive against the reference app.** *Done:* Playwright MCP, plus the app at `http://reference.test`. The Filament UI has almost no tests, and clicking through as a non-expert admin (upload, replace, edit a list) would find the off-path problems that reading code only predicts.
    *   Two browser sessions at once, to test two admins replacing a template concurrently (review U4). *Available:* two Playwright contexts.
    *   More than one seeded user: a platform admin, a member of team A, a member of team B, and one with no rights. *To do in the run:* throwaway seeders. Today the reference app has one user who can do everything, so authorisation and cross-team leaks (review U6, U10, P3) cannot be exercised.
    *   Database notifications switched on in the reference admin panel. *To do in the run:* throwaway. Failure notifications go to the database, and the panel does not enable them, so queued failures are invisible in the UI today.
*   **Two teams with data in the reference app.** *To do in the run:* throwaway seeders. A second team, a private choice entry and a removed entry for one of them, and one shared lookup dataset with a record from each team. Without this the owner-leak cases have nothing to leak.
*   **Recording what the real Central returns.** *Approved, not committed:* save the actual responses (submission list, OData feed with a geopoint and a repeat, attachment list for a partly uploaded submission, error bodies) to the gitignored recordings folder. Use them to correct the synthetic payloads in the committed scenario tests.
*   **Optional: an S3-compatible disk (for example MinIO).** *Not set up.* The media code assumes local paths (review P24). Only worth it if any host stores media on S3.

**What I will check first when this is available**

In this order, because the first three change the redesign's priorities:

1.  What the app-user token in the QR code can do (review P1): `GET /v1/key/<token>/projects/<id>/forms/<form>/submissions` must return 403. If it returns data, this is a live security problem on Groundswell staging, which runs the same Central version, not a design note.
2.  The shape Central really returns for geopoints, late attachments and the attachment list (review P11, P12). These are marked _(inferred)_ in the review.
3.  A full run on a fresh MySQL database: migrate, upload, deploy, publish (review F9, P7).
4.  The 28-step runbook in part 4 of the review, recording actual against predicted.
5.  The form-definition hotfix scenarios from the ledger against the real import pipeline: re-import the same workbook twice and compare ids (F1), re-import with a team variant present (F2), two workers (F15).
6.  The admin UI click-through.

Output of that update: part 4 of the review rewritten with real results, _(inferred)_ labels removed or the finding withdrawn, new ledger rows for anything found, and the skipped steps in `packages/odk-link-core/tests/Unit/Scenarios/` extended with synthetic fixtures shaped by the recordings. The decisions above are also recorded in section 9 of the target design.

**Housekeeping that affects accuracy**

*   **Fresh `vendor/` installs per package.** *Approved:* worktrees and `composer install`. The root `CLAUDE.md` warns that a long-lived `vendor/` hides failures (missing `APP_KEY`, different Larastan inference).
*   **PHP extensions.** PHP 8.4 is the default and `php8.5` is also installed. Loaded: `pdo_mysql`, `pdo_sqlite`, `zip`, `gd`, `intl`, `mbstring`, `bcmath`, `pcntl`. Not loaded: `imagick`, and no coverage driver. *Done (2026-12-01):* `php8.4-pcov` is installed and loaded.
*   **Branches.** *Settled:* work on `package-review-and-redesign`; worktrees allowed. Local `dev` is 2 commits behind `origin/dev`.
*   **`Hot_Fix_List.xlsx`.** *Done:* deleted. [plans/2026-11-27-hotfix-requirements-ledger.md](plans/2026-11-27-hotfix-requirements-ledger.md) is the record; new hotfixes add a ledger row. `openpyxl` is now installed.
*   **Node is present** (v24, npm 11), so the Filament package's CSS can be rebuilt during step 7 work.
*   **GitHub access.** `gh` is authenticated; the Groundswell app is also checked out locally.

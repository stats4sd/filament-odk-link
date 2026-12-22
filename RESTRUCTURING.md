# Restructuring: filament-odk-link → odk-link monorepo

**Status**: In Progress

Steps 1–6 are complete. Step 6b review is complete. The plans were revised on 2026-12-21 to reflect the [2 December decisions](docs/ODK%20Link%20Target%20Design.html#decisions) and [21 December confirmations](docs/plans/2026-11-27-target-design.md#9-decision-record). Part C has started: C1 (test harness) and C2 (fresh schema, models, host API, operations) are done. C3 (template import, revisions and distribution) is done. The five additional abilities are in place. C4 (owner actions, form resolution and validation) is done. C5 (Central transport, provisioning and access) is done against the fake and, on 2026-12-22, against a real ODK Central v2026.3.1 for session recovery, projects, the workbook check and app-user access (20 tests in `apps/reference/tests/Central`); a stopped or slow server and parallel first requests are proved against the fake and MySQL only. C6 (build, deploy and publish) is next. The packages currently offer no form workflow: C6 to C10 rebuild it. The step 7 UI has not started. Staging containment is handled outside this roadmap. Step 7 runs alongside the corresponding core work.

**Branch**: one branch per step off `dev` (`restructure` for step 2, `reference-app` for step 3, `restructure-step-5-filament-package` for step 5, `restructure-step-6-renames` for step 6) **Started**: 2026-09-08 **Origin**: [docs/code-reviews/2026-07-06-architecture-package-vs-app.md](docs/code-reviews/2026-07-06-architecture-package-vs-app.md) and its companion [docs/code-reviews/2026-07-06-package-review.md](docs/code-reviews/2026-07-06-package-review.md). Documentation was added to version control in PR #153; implementation records now accompany the tracked roadmap.

This file is the working log for the restructure. Keep the Status line and the Roadmap checkboxes current. Delete this file, or fold it into a change log under `docs/change-logs/`, when the roadmap is complete.

## Goal

The original review identified three reasons why feature work was split between the package and its hosts. These describe the starting point before steps 2–6.

1. **The package boundary is fictional.** Shipping code imports `App\Models\*`, scans the host `App\Models` namespace via `ClassFinder`, and hard-codes `Role::findByName('Super Admin')`.
2. **The packaged UI has no seams.** Resources hard-wire schema/table classes, widgets hold logic in blade views, there is no translation layer. Real UI work escapes into the host app.
3. **Every change is a two-repo, two-release dance.** Change core, tag, bump app, test, find a gap, repeat.

Forking a base app per client was considered and rejected: the apps are mostly shared with a little different, and the ODK Central integration is exactly the code you least want in N drifting copies.

## Declared end state

```
odk-link/                         (this repo, renamed from filament-odk-link)
├── composer.json                 workspace shell: path repo → packages/*, delegating scripts
├── packages/
│   ├── odk-link-core/            headless domain core, versioned dependency
│   └── odk-link-filament/        runtime admin plugin and reusable team components
├── apps/
│   └── reference/                thin Laravel + Filament app consuming both packages by path
├── docs/                         tracked plans, change-logs and code-reviews
└── .github/workflows/            per-package CI + subtree split on tag
```

- **`odk-link-core`** owns actions, form resolution, versioned builds, Central access, data processing, operations, the MySQL schema and host contracts. No Filament, host model imports or hard-coded roles. Tested in isolation with Pest and Orchestra Testbench.
- **`odk-link-filament`** ships `OdkLinkAdmin` with options, screens, views and assets. Hosts compose team components into their own pages. Test the package in isolation and the complete workflows in real panels in the reference app.
- **`apps/reference`**: what a client app looks like after installing both packages. Owns a `Team` model and a `User` model, wires the admin and team panels. Doubles as the manual test surface and the UI test host. Has its own `composer.json` with `"url": "../../packages/*"`.
- **Publishing**: the monorepo is the source of truth. Packagist needs one repository per package, so CI pushes read-only subtree splits to `stats4sd/odk-link-core` and `stats4sd/odk-link-filament` on tag. Consumers outside the monorepo `composer require` tagged versions from those.

## Decisions made

| Decision | Choice | Why |
| --- | --- | --- |
| Fresh repo vs in place | Restructure in place on a branch with `git mv` | Keeps 587 commits of history and blame, the open issues, and PR references. The hard work is the boundary, not the file locations, and a blank repo invites rewriting the core while splitting it. |
| Vendor layout | Per-package `vendor/`; root scripts delegate via `composer --working-dir=packages/<name> <script>` | A path-required package's `autoload-dev` and `post-autoload-dump` are ignored for non-root packages, so running the core suite from a root vendor would mean duplicating test autoload and the Testbench discover step. Per-package vendor also matches how the split repos are tested. |
| Root `require` of core | Kept, as a smoke check | Proves the package's dependency set resolves and gives the IDE and PHPStan one vendor to index. Costs a duplicate Filament install at root. Drop it if that becomes annoying. |
| Path repo URL | Glob `packages/*` | Adding `odk-link-filament` later needs only a `require` line and `:filament` script variants. |
| Breaking changes | One release, one migration guide | Package rename, namespace rename, config file rename, plugin class rename all land together with the split. Consumers face one `composer require` change either way. |
| Contracts before UI extraction | Step 4 before step 5 | Purging host coupling is useful to existing consumers even if the split stalls, and it reveals the dependency graph the extraction has to cut. |
| Runtime UI | Keep `OdkLinkAdmin` and ship team-facing components | Existing hosts can receive fixes through Composer. The December decisions supersede the [November stubs proposal](docs/plans/2026-11-23-restructuring-step-7-filament-stubs.md). No UI copy command or stub drift check is planned. |
| Root `composer.lock` | Committed. `composer.lock` was removed from the root `.gitignore` during step 2 | Workspace of type `project`, so the lock is meaningful. Side effect: `packages/odk-link-core/composer.lock` is now also tracked because the package has no `.gitignore` of its own. Add one if the package lock should stay untracked. |
| Installation | Core `odk-link:install` and documented host panel registration | Publish config and migrations. Keep UI code in the runtime package. |
| Database | Fresh MySQL schema with foreign keys on and `odk_` domain tables | A host rebuilds at cutover. The new design removes the Platform model, locale layer and extension variants. |
| Form scope | One form per owner per template, independent choice lists across templates | Use separate templates for similar questionnaires. They can populate the same data table. |
| Mapping changes | A changed mapping requires a new version at the next explicit publish | Existing submissions retain the mapping of their build. Historical moves would require a future manual workflow. |
| Admin access | The host authorises users and actions, with access denied by default | Authorised platform admins see team-owned customisations read-only unless the host explicitly grants more access. |
| Data model | One immutable snapshot per form build, JSON records for answers, entity lists for reference data | Each submission retains the interpretation of its own build. |
| Package, namespace and config names | `stats4sd/odk-link-core` / `Stats4sd\OdkLink\Core`, `stats4sd/odk-link-filament` / `Stats4sd\OdkLink\Filament`, config `odk-link.php`, view namespace `odk-link::`; env keys unchanged (confirmed 2026-11-23) | Full mapping in the step 6 plan. |
| Outstanding bug work | Superseded by Part C | B12, B13 and B15 (#132–#134) are defects in code the redesign replaces, so they are not fixed in the old code: title rewriting in the workbook (#132, replaced by the C6 build), unbalanced repeats at import (#133, C3 validation) and processing dispatched before media is attached (#134, C9 ingestion order). Close each issue when its milestone merges with a test for the case. |

## Open decisions

- **GitHub repo rename.** `filament-odk-link` → `odk-link`. GitHub redirects the old URL. Do it when the split repos are created so the names line up.
- **Host inventory.** Identify consumers to notify about the fresh schema and breaking release. Groundswell rework is a separate host project after package acceptance.

## Roadmap

Use milestone PRs off `dev`. Step 6b and step 7 share the [Part C verification rules](docs/plans/2026-12-01-part-c-redesign.md#verification-and-release-readiness).

- [x] **1. Close out the remaining ⚠️ items from the package review.** Fixing is deferred by decision; tracking is done. B14 was fixed on `pre-publish-fixes`; B12, B13 and B15 are open as #132, #133 and #134.
- [x] **2. Mechanical move into `packages/odk-link-core`.** Merged as PR #149.
  - [x] `git mv` the whole package into `packages/odk-link-core/` (all files renamed, history preserved). `stubs/.gitkeep`, `test.txt`, `bin/build.js` and `.phpunit.cache` were deleted rather than moved.
  - [x] Root `composer.json` written and validated. Path repo resolves the core as `dev-restructure` in a dry run.
  - [x] Run the core suite from its new location and confirm green: `composer test` at root, or `composer test` inside `packages/odk-link-core`.
  - [x] Fix `.github/workflows/*`. They still reference root `composer.json` and `vendor/bin/pest`. They are also stale independent of the move: `run-tests.yml` targets branch `main`, PHP 8.1/8.2, Laravel 10, while the package targets PHP 8.4, Laravel 13 and merges to `dev`. Rewrite rather than patch. Plan: [docs/plans/2026-09-08-github-workflows-monorepo.md](docs/plans/2026-09-08-github-workflows-monorepo.md) (local only, `docs/` is gitignored).
  - [x] Add a root `CLAUDE.md` pointing agents at the package-level `packages/odk-link-core/CLAUDE.md` and this file, and repair the `@.claude/...` includes in the package `CLAUDE.md` (the `.claude/` directory stayed at root). The untracked root `AGENTS.md` from before the move is gone. **Correction (step 3):** this was ticked in PR #149 but the root `CLAUDE.md` was never committed and the package includes were still broken. Both landed in the step 3 PR.
  - [x] Commit, PR to `dev`.
- [x] **3. Add `apps/reference`.** Fresh Laravel 13 + Filament 5 install with `Team` and `User`, an `admin` panel loading `OdkLinkAdmin` and a tenant `team` panel, requiring core by path. Published package config and migrations committed, seeded roles/user/team/platform, 17 smoke tests, `reference-ci.yml`. The original plan `docs/plans/2026-09-08-reference-app.md` was local only. Details in [apps/reference/README.md](apps/reference/README.md).
- [x] **4. Purge host-app coupling behind contracts.** Merged as PR #154. Canonical `FormOwner`/`PlatformUser`, injectable submission processing and notification recipients, validated current-owner and notification-delivery seams, explicit model registry, independent core registration and Filament adapters replace the actual host/UI coupling. Reference models/config demonstrate these contracts. Architecture tests cover shipping source, migrations, config and routes. Core tests: 234 passed; reference: 22 passed, one existing skip; both Pint checks and Composer validation pass. A 2026-11-23 follow-up review fixed three issues ([review](docs/code-reviews/2026-11-23-step-4-pr-154-review.md)). Plan: [docs/plans/2026-09-18-restructuring-step-4-host-contracts.md](docs/plans/2026-09-18-restructuring-step-4-host-contracts.md).
- [x] **5. Extract `packages/odk-link-filament`.** `git mv` of `src/Filament`, `src/Forms`, `src/Testing`, `OdkLinkAdmin`, the Filament views, CSS source and build, and the npm config into `packages/odk-link-filament` (Composer name `stats4sd/odk-link-filament`). Namespaces unchanged. The umbrella `FilamentOdkLinkServiceProvider` and unreferenced assets were deleted. Core no longer installs Filament or Livewire. Removing Filament exposed two hidden transitive dependencies, `spatie/laravel-medialibrary` and `kirschbaum-development/eloquent-power-joins`, which the core now requires directly. The UI package has its own Testbench suite, PHPStan, Pint and `filament-ci.yml`. Core tests: 237 passed. Filament tests: 16 passed. Reference: 22 passed, one existing skip. Plan: [docs/plans/2026-11-23-restructuring-step-5-filament-extraction.md](docs/plans/2026-11-23-restructuring-step-5-filament-extraction.md). Change log: [docs/change-logs/2026-11-23-restructuring-step-5-filament-extraction.md](docs/change-logs/2026-11-23-restructuring-step-5-filament-extraction.md).
- [x] **6. Renames.** Core is `stats4sd/odk-link-core` / `Stats4sd\OdkLink\Core`, the UI is `Stats4sd\OdkLink\Filament` (its redundant `src/Filament/` level flattened), config `odk-link.php`, view namespace and publish tags `odk-link`, install command `odk-link:install`, asset key `stats4sd/odk-link-filament`, broadcast names `OdkLink.*`. A core migration rewrites pre-rename class names in polymorphic type columns; the planned morph map was dropped (see change log). `packages/odk-link-core/UPGRADING.md` started. First commit carries the step 5 review fixes. Core tests: 239 passed. Filament: 16. Reference: 22 passed, one existing skip. Change log: [docs/change-logs/2026-11-23-restructuring-step-6-renames.md](docs/change-logs/2026-11-23-restructuring-step-6-renames.md). Plan: [docs/plans/2026-11-23-restructuring-step-6-renames.md](docs/plans/2026-11-23-restructuring-step-6-renames.md).
- [ ] **6b. Review and redesign both packages.** Follow the [target design](docs/plans/2026-11-27-target-design.md), [Part C plan](docs/plans/2026-12-01-part-c-redesign.md) and [requirements ledger](docs/plans/2026-11-27-hotfix-requirements-ledger.md). The [original plan](docs/plans/2026-11-27-package-review-and-redesign.md) records the earlier scope.
  - [x] Part B. Requirements inventory and [measured review](docs/code-reviews/2026-12-01-package-review-round-2.md) using MySQL, Central and a browser.
  - [x] Align planning documents with the HTML decisions and subsequent review. Record D3, D6, D26–28 and M1 as confirmed. Use the remaining defaults unless implementation warrants reassessment.
  - C0. Staging containment. Handled in the existing live systems by their owners, outside this roadmap. Not a blocker for C1 onwards. The security requirements of the new design are unchanged (C2, C5–C6, C8, step 7).
  - [x] C1. MySQL test harness, recorded fake, fixtures and real-Central scenario. All three suites run on MySQL with foreign keys on, locally and in CI. Core: 290 passed, 28 skipped. Filament: 22. Reference: 40 passed, one existing todo. The real-Central suite is scaffolded and has not yet run against a live Central. Change log: [docs/change-logs/2026-12-21-part-c-c1-test-harness.md](docs/change-logs/2026-12-21-part-c-c1-test-harness.md).
  - [x] C2. Fresh schema, host contracts, permissions, private media and operations. In three PRs, designed in [docs/plans/2026-12-21-part-c-c2-implementation.md](docs/plans/2026-12-21-part-c-c2-implementation.md).
    - [x] C2a. 27 `odk_` tables, models, factories and morph aliases. Everything bound to the old schema removed from all three projects. Core: 809 passed, 144 skipped. Filament: 17 passed, 3 skipped. Reference: 37 passed, 11 skipped. Both PHPStan baselines are empty. Change log: [docs/change-logs/2026-12-21-part-c-c2a-schema-and-models.md](docs/change-logs/2026-12-21-part-c-c2a-schema-and-models.md).
    - [x] C2b. Boot validation and `odk-link:check`, access gate with a deny-by-default authoriser, language installer, private disk and authorised downloads. Core: 1,031 passed, 143 skipped. Filament: 20 passed, 3 skipped. Reference: 127 passed, 11 skipped. Change log: [docs/change-logs/2026-12-21-part-c-c2b-host-api.md](docs/change-logs/2026-12-21-part-c-c2b-host-api.md).
    - [x] C2c. Operation lifecycle, failure notifications and deletion guards. Core: 1,208 passed, 143 skipped. Filament: 25 passed, 3 skipped. Reference: 129 passed, 11 skipped. Change log: [docs/change-logs/2026-12-21-part-c-c2c-operations.md](docs/change-logs/2026-12-21-part-c-c2c-operations.md).
  - [x] C3. Import revisions, automatic data mappings, distribution and form sync. Change log: [docs/change-logs/2026-12-21-part-c-c3-template-import.md](docs/change-logs/2026-12-21-part-c-c3-template-import.md). Design: [docs/plans/2026-12-21-part-c-c3-implementation.md](docs/plans/2026-12-21-part-c-c3-implementation.md).
    - [x] C3a. Workbook reader, parser, validator and `InspectTemplateWorkbook`; queue `retry_after` check. Core: 1,460 passed, 86 skipped. Filament: 25 passed, 1 skipped. Reference: 134 passed, 8 skipped.
    - [x] C3b. Template creation and import under the template lock, revisions, upsert, sweep, default data tables, events and the success notification. Core: 1,607 passed, 78 skipped. Filament: 25 passed, 1 skipped. Reference: 135 passed, 7 skipped.
    - [x] C3c. Module and choice list settings, distribution, form creation, withdrawal and form sync; performance test. Core: 1,698 passed, 78 skipped. Filament: 25 passed, 1 skipped. Reference: 147 passed, 7 skipped.
  - [x] Before C4. Separate form management, form and template deletion, app users and owner archive. [Change log](docs/change-logs/2026-12-22-part-c-abilities.md).
  - [x] C4. Owner adaptation, languages, form resolution and validation. Change log: [docs/change-logs/2026-12-22-part-c-c4-owner-content.md](docs/change-logs/2026-12-22-part-c-c4-owner-content.md). Design: [docs/plans/2026-12-22-part-c-c4-implementation.md](docs/plans/2026-12-22-part-c-c4-implementation.md).
    - [x] C4a. Module selection, owner choices, hidden choices, languages, owner text, form resolution and validation. Core: 1,943 passed, 78 skipped.
    - [x] C4b. Replacements, an owner's own modules, questions and lists, data mapping. Core: 2,252 passed, 75 skipped. Filament: 25 passed, 1 skipped. Reference: 178 passed, 7 skipped.
  - [x] C5. Central transport, provisioning and access. Change log: [docs/change-logs/2026-12-22-part-c-c5-central.md](docs/change-logs/2026-12-22-part-c-c5-central.md). Design: [docs/plans/2026-12-22-part-c-c5-implementation.md](docs/plans/2026-12-22-part-c-c5-implementation.md). The real-Central steps ran on ODK Central v2026.3.1 (20 tests pass) and the C5 fixtures are recorded from it; what the server showed and what it cannot show is in the design's "As verified on ODK Central" list and in [apps/reference/tests/Central/README.md](apps/reference/tests/Central/README.md).
    - [x] C5a. Central client, sessions, the workbook check on Central, projects. Core: 2,507 passed, 74 skipped. Filament: 25 passed, 1 skipped. Reference: 179 passed, 7 skipped.
    - [x] C5b. App users, form access, credentials and revocation. Core: 2,639 passed, 73 skipped. Filament: 25 passed, 1 skipped. Reference: 196 passed, 7 skipped.
  - [ ] C6. Immutable builds, resumable deployment and publication.
  - [ ] C7. Form translation round trip.
  - [ ] C8. Entity lists, CSV delivery and Central sync.
  - [ ] C9. Pulls, submission processing, JSON records and archive.
  - [ ] C10. Historical export.
- [ ] **7. Runtime Filament UI.** Deliver incrementally against the new core. Keep the reference panels working as each slice lands.
  - [ ] 7a. Admin plugin, template and mapping workflows, permissions and operations.
  - [ ] 7b. Team components for adaptation, translation, draft testing, publishing and access.
  - [ ] 7c. Data, submissions, lists, operations, archive and export.
  - [ ] Joint Part C and UI acceptance. Verify the ledger, fresh host, real Central scenario, scale and tenant boundaries before release or Groundswell rework.
- [ ] **8. Release plumbing.** Replace the `dev-dev` pins and path repos in the packages' published `composer.json` with version constraints; decide lockstep or independent versioning; make `tests (PHP 8.5)` a required check. Subtree split workflow to read-only repos, register both on Packagist, rename the GitHub repo, finish the migration guide from `UPGRADING.md`, tag. Confirm #132–#134 (B12, B13, B15) were closed by C6, C3 and C9.

## Notes for whoever picks this up

- **Groundswell staging.** `staging-hotfix-20261026` forked from `dev` on 2026-08-03 before the restructure. The review covered 19 non-merge commits through `b436265` and the pinned Groundswell submodule. Preserve requirements and tests in the ledger. No code is ported and no further old-line development is planned. Containment of the live systems (C0) is handled in those systems and does not block this work. After joint package acceptance, review `stats4sd/groundswell_platform` against the new contracts and plan its database rebuild, panel integration and cutover (parent plan E). Retire the old line at cutover.
- The move happened on branch `restructure`, merged to `dev` as PR #149 on 2026-09-08 (roadmap step 2 complete).
- Root `.gitignore` patterns for `vendor` and `node_modules` are unanchored, so they cover nested package directories. `docs/` became tracked in PR #153. `composer.lock` is no longer ignored anywhere.
- The core's `post-autoload-dump` runs `testbench package:discover`. That only fires when the core is the Composer root, which is why tests must run inside `packages/odk-link-core` and not against the root vendor.
- Testbench stays for the core even after the reference app exists. The reference app is for the UI layer and manual checks, not a replacement for isolated package tests.
- Follow the [working patterns](.claude/code-project-working-patterns.md). Link each implementation change log to the revised Part C plan.
- CI lives in `.github/workflows/core-ci.yml` and runs inside `packages/odk-link-core`. [.github/workflows/README.md](.github/workflows/README.md) is the tracked reference for every workflow and the repo settings they rely on. Per-package suites for later steps are a copy of `core-ci.yml` with a different working directory.
- `tests (PHP 8.5)` has passed in `core-ci` and `filament-ci` since PR #172 (Laravel Excel 4 / PhpSpreadsheet 5) removed the PhpSpreadsheet 1.x blocker. It is not a required check yet; step 8 makes it one.
- The `dev` ruleset ("Tests Pass") requires `tests (PHP 8.4)`, `phpstan` and `pint` from `core-ci`, and since 2026-11-24 also `filament tests (PHP 8.4)`, `filament phpstan`, `filament pint` and `reference tests (PHP 8.4)`, with the strict up-to-date policy: a PR must be rebased or merged with `dev` before it can merge, so expect to re-run CI after any other PR lands. Direct pushes to `dev` are blocked by the same rule; every change goes through a PR, including doc-only edits like this one.
- Repo-level "Allow auto-merge" is off. Dependabot's `gh pr merge --auto` therefore errors out rather than merging; Actions bumps still need a manual merge click after CI. Enable it in repo settings if hands-off Actions bumps are wanted; the ruleset now provides the CI gate that was missing.
- `PROJECT_ACCESS_TOKEN` was rotated on 2026-09-08 and the issue auto-assign workflow succeeds again. If it starts failing with `Bad credentials`, the PAT has expired: rotate, do not debug.
- `filament-ci.yml` (step 5) is a copy of `core-ci.yml` with the working directory changed and every job name prefixed `filament`. **Prefix the job names in any new workflow**: required status checks match by check-run name across all workflows, so a second job called `pint` would be indistinguishable from the required `core-ci` one and could block merges.
- `reference-ci` installs from the committed `apps/reference/composer.lock`; Composer does not re-resolve a path package's `require` on `install`, so a change to either package's `composer.json` must be followed by `composer update stats4sd/odk-link-core stats4sd/odk-link-filament` in the app and a lock commit, or reference CI tests the old transitive set. The same goes for the Filament package's own lock after a core `composer.json` change (`composer update stats4sd/odk-link-core` in `packages/odk-link-filament`).
- The reference app holds **published copies** of the package config and migrations (`apps/reference/config/odk-link.php`, `apps/reference/database/migrations/2026_09_08_*`). The package never calls `runsMigrations()`, so publishing is the only way a host gets the schema. When the core adds a migration, re-publish in the app and commit; re-publishing keeps existing timestamps and appends new files, so a migration that must run mid-sequence needs a manual rename. Procedure in the app README.
- The [round-two review](docs/code-reviews/2026-12-01-package-review-round-2.md) supersedes the original reference app observations. MySQL migration succeeded on the old schema. Rollback, missing constraints and missing columns failed checks. C2a replaced that schema and its published copies; the reference app now requires MySQL.
- The reference app currently has a tenant panel with no package team screens. Step 7 adds components explicitly to the host's pages.
- Since step 6 the packages have separate namespaces (`Stats4sd\OdkLink\Core\`, `Stats4sd\OdkLink\Filament\`). Both `ShippingBoundary` arch tests forbid the old `Stats4sd\FilamentOdkLink\` prefix; the only allowed occurrence is the core's `035_rename_odk_link_class_names` migration.
- Since C2a the core stores stable morph aliases (`odk_template`, `odk_form`, …) in polymorphic columns, merged into the morph map without enforcing it. Host models never enter the map.
- A host's queue `retry_after` must be above the operation job timeout (540 seconds by default). `odk-link:check` warns when it is not, and the reference app defaults to 660.
- Skipped tests name their restoring milestone through `restoreIn()`. Before closing a milestone, search for its label (`grep -rn "restoreIn('C3'" packages/*/tests apps/reference/tests`) and restore every hit.
- `packages/odk-link-core/UPGRADING.md` collects breaking changes for the step 8 migration guide. Add to it in the same PR as any breaking change.
- `OdkLinkFilamentServiceProvider` calls `$this->app->register(OdkLinkCoreServiceProvider::class)` before binding its adapters. That makes the adapter bindings win regardless of package discovery order; `tests/Ordering` in the Filament package covers the core-first order.
- `.env` files cannot be read or written by the agent tooling in this repo (permission deny rule). The app README documents the `.env` lines a developer adds by hand; `.env.example` is the untouched skeleton copy.

# Part C, C1: test harness

Implements [C1 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c1-establish-the-test-harness), roadmap step 6b in [RESTRUCTURING.md](../../RESTRUCTURING.md). Branch `part-c/c1-test-harness`. Tests, fixtures, seeders and CI only: no package source or migration changed.

## Outcome

| Suite | Before (SQLite, foreign keys off) | Now (MySQL, foreign keys on) |
| --- | --- | --- |
| Core | 243 passed, 20 skipped | 290 passed, 28 skipped |
| Filament | 17 passed | 22 passed |
| Reference | 22 passed, 1 todo | 40 passed, 1 todo |

PHPStan and Pint pass in both packages with untouched baselines. Pint passes in the reference app.

| Proof item | Test |
| --- | --- |
| All three suites run independently on MySQL | Each has its own database (`odk_link_core_test`, `odk_link_filament_test`, `odk_link_reference_test`) and CI service |
| An enforced foreign key | Core `Smoke/ForeignKeyEnforcementTest`, Filament `Feature/DatabaseHarnessTest`, reference `Feature/SeededProfilesTest` |
| An executed Filament action | Filament `Feature/DatasetActionsTest`: create form submit, validation failure, edit page delete action |
| A fake Central response matching the recorded shape | Core `Unit/Support/FakeOdkCentralShapeTest` against `tests/fixtures/central/*.json` |
| Known rollback failure recorded for C2 (F39) | Core `Smoke/MigrationRollbackTest`, skipped as `F39 – restore in C2` |

## Changes

### Connection convention

- Env vars `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`. Defaults (`mysql`, `127.0.0.1`, `3306`, the suite's database, `root`, empty password) are non-forced `<env>` entries in each `phpunit.xml.dist` and in `apps/reference/phpunit.xml`, so a process env or a local `phpunit.xml` overrides them.
- The package `TestCase` classes no longer fix the connection.
- Teardown order: Testbench's `loadMigrationsFrom()` migrates and rolls back around every test once `RefreshDatabase` has migrated, which dropped `teams` before the tables referencing it. Both packages now register the migration paths with the migrator, so there is one `migrate:fresh` per process and a transaction per test.
- A core test that runs DDL uses `tests/Support/ChangesSchema.php`, because MySQL commits implicitly on DDL.
- Core `phpunit.xml.dist` sets `memory_limit` to 512M. Some random orders exceeded PHP's 128M default before this work.

### Test corrections (core)

- A SQLite-only error message, an unordered `pluck` compared in order and a test passing a version id as a module id were fixed.
- The alternate-owner-table test moved from `Headless/BootstrapTest.php` to `Headless/AlternateOwnerTableTest.php`.
- Seven tests that asserted a defect as the expected result now assert the correct behaviour and are skipped until their milestone:

| File | New title | Finding / ledger | Restored in |
| --- | --- | --- | --- |
| `Unit/Services/OdkSubmissionServiceTest.php` | stores a submission whose form version is unknown and still ingests the others | P13 / L94 | C9 |
| `Unit/Http/SubmissionControllerTest.php` | does not register the submission update route | P2 / L84 | C2 |
| same | answers 404 at the old submission update URL without calling Central | P2 / L84 | C2 |
| `Unit/Models/EntityDatasetRelationsTest.php` | returns the variables of the entity's own dataset with their values | P3 / L93 | C8 |
| same | returns the values of entities in the variable's own dataset only | P3 / L93 | C8 |
| `Unit/Imports/XlsformTemplateChoiceListImportTest.php` | records the file a select_one_from_file row needs as an attachment of the template | F16 / L56 | C3 |
| `Unit/Services/OdkProjectServiceTest.php` | creates the app user without giving it a role on the project | P1 / L91 | C5 |

The review counts six such tests and names five. The sixth was not identified with certainty, so both likely candidates were replaced.

### Fake ODK Central

`tests/Support/FakeOdkCentral.php` is now a stateful in-memory Central with no dependence on package models, split into one trait per endpoint group under `tests/Support/Central/`. It covers sessions (including `401.2`), projects, app users and assignments, forms, drafts, draft attachments, the submission list and OData feed, edits, deletions, review states, submission attachments, entity lists and entities, plus injectable failures and a request log. A request it does not model throws instead of answering.

Each shape fixture states its source. **Recorded** shapes come from the review's measurements of Central v2026.3.1: the submission list, the feed and its `__system` block, the attachment list and its 404, and the problem codes. **Documented** shapes (projects, app users, forms, drafts, entity lists) were written from the API reference without access to a Central, so the shape test guards those against drift only. Confirm them on the first real-Central run.

### Scenario inventory

Skip messages in `Unit/Scenarios/PostPublishIngestionScenarioTest.php` now read `<finding> / <ledger> – restore in <milestone>`. No assertion changed.

| Step | Title | Finding | Ledger | Milestone | Runs today |
| --- | --- | --- | --- | --- | --- |
| 1 | stores a new submission and projects it into one entity | baseline | L94, L95 | re-point in C9 | yes |
| 2 | does nothing when the same poll runs again | baseline | L94 | re-point in C9 | yes |
| 3 | keeps an answer of zero | baseline | L95 | re-point in C9 | yes |
| 4 | replaces the entity when a submission is edited on Central | P8 | L95 | C9 | no |
| 5 | projects once when the processing job is retried | P8 | L95, L96 | C9 | no |
| 6 | still ingests the older submissions when a newer one has an unknown form version | P13 | L94 | C9 | no |
| 7 | stores a location answer | P11 | L95 | C9 | no |
| 8 | removes a submission that was deleted on Central | P15 | L95 | C9 | no |
| 9 | keeps polling after a locally deleted submission is edited on Central | P14 | L94 | C9 | no |
| 10 | does not project when the root section has no dataset, and says why | P9 | L95 | C9 | no |
| 11 | keeps the values of two datasets apart when they share a variable name | P3 | L93 | C8 | no |
| 12 | refuses the submission update route to a guest without calling Central | P2 | L84 | C2 | no |
| 13 | projects nested repeats, zero values and select_multiple answers | regression | L95 | re-point in C9 | yes |
| 14 | fetches a photo that reaches Central after the first poll | P12a | L94 | C9 | no |
| 15 | keeps ingesting when an expected attachment is not on Central yet | P12b | L94 | C9 | no |
| 16 | keeps one copy of an attachment when the submission is edited | P5 | L94 | C9 | no |
| 17 | projects once when two polls overlap | P8, P21 | L94, L95 | C9 | no |
| 18 | leaves no partial entities when projection fails part-way | P8 | L95 | C9 | no |
| 19 | projects once when a normal poll follows the quiet pull | P14 | L94 | C9 | no |
| 20 | keeps renamed and removed questions of a submission on the previous form version | P9 | L90, L95 | C9 | no |
| 21 | still projects a select_multiple answer whose choice list cannot be resolved | P10 | L95 | C9 | no |
| 22 | records a rejection made on Central and leaves it out of the projection | P15, D12 | L95 | C9 | no |
| 23 | signs in again once when Central has dropped the session | P20 | L88 | C5 | no |
| 24 | keeps the entities of an edited submission when the app timezone is not UTC | P16 | — | C9 | no |

Every step seeds the old tables, so C2 skips or re-points all 24, including the four that run today. Step 19 exercises the quiet pull, which C2 removes.

The real-Central runbook (review steps 0–28) is mapped to milestones in [apps/reference/tests/Central/README.md](../../apps/reference/tests/Central/README.md).

### Synthetic fixtures

`tests/fixtures/workbooks/`, documented in `tests/fixtures/README.md` and checked by `Unit/Fixtures/WorkbookFixturesTest.php`:

- `template-v1.xlsx` and `template-v2.xlsx`: one template with three languages (`en`, `fr`, `fr-SN`), a cascading select, a file-based select, an entity-list reference, nested and flat repeats and an image. Revision two renames a question, removes a repeat, renames and removes choices and adds a module.
- `malformed/`: duplicate question names, unbalanced group, unbalanced repeat, missing list, duplicate choices, `or_other`, unknown language, missing module key.
- `warnings/unused-choice-list.xlsx` and `attachments/`.

The module key column is `module`, the convention already used in `tests/assets`. The design does not name the column. Regeneration is content-stable, not byte-stable.

### Reference app

- Seeders split into `RolesAndPermissionsSeeder`, `ReferenceUsersSeeder` and `OdkLinkSeeder`, so C2 can replace the package side alone.
- Two teams and four profiles, all with password `password`:

| User | Role | Team | Admin panel |
| --- | --- | --- | --- |
| `admin@example.com` | `Super Admin`, `admin` | Reference Team | yes |
| `panel-admin@example.com` | `Panel Admin` | Second Team | yes |
| `manager@example.com` | `Team Manager` | Reference Team | 403 |
| `member@example.com` | `Team Member` | Reference Team | 403 |

- **Behaviour change**: `User::canAccessPanel()` requires the `access admin panel` permission for the admin panel. It returned `true` for everyone.
- `manage team forms` and `view team forms` are seeded and not yet checked by any code. The C2 authoriser maps to them.
- `tests/Central/`: an opt-in suite (`vendor/bin/pest --testsuite=Central`, enabled by `ODK_E2E_URL`, `ODK_E2E_USERNAME`, `ODK_E2E_PASSWORD`) whose sandbox creates projects named `odk-link-e2e-<timestamp>-<random>` and deletes only those. Excluded from `composer test` and CI.

### CI

The tests job in `core-ci`, `filament-ci` and `reference-ci` runs against a `mysql:8.4` service with the suite's database. No job was renamed. PHPStan and Pint jobs need no database.

## Not verified

- The Central suite has never run against a live Central. Its endpoint shapes come from the documented API.
- `php artisan migrate:fresh --seed` was not run in the reference app, because it would use the developer's `.env` database. Seeding is proven through the tests.
- The MySQL services in CI are first exercised by this PR's own run.
- The local MySQL is newer than the 8.4 that CI pins.

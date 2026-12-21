# Part C, C2a: fresh schema, models and removal of the old code

First of three PRs for [C2 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c2-fresh-schema-contracts-permissions-and-operations), following the [C2 implementation design](../plans/2026-12-21-part-c-c2-implementation.md). Branch `part-c/c2a-schema-and-models`, stacked on `part-c/c1-test-harness`. This is the breaking transition: a host database must be rebuilt.

## Outcome

| Project | After this PR |
| --- | --- |
| Core | 27 `odk_` tables in 28 migrations, 27 models with factories, morph aliases, slimmed host contracts. No routes, jobs, events, listeners or commands other than `odk-link:install`. The Central client keeps authentication and project create, rename and archive |
| Filament | `OdkLinkAdmin` registers no resources, pages or widgets. The provider keeps the view namespace, stylesheet and operation notifier |
| Reference | Both panels boot with dashboards only. `Team` implements the new `FormOwner`. Published migrations replaced. MySQL is required |

| Suite | Before | Now |
| --- | --- | --- |
| Core | 290 passed, 28 skipped | 809 passed, 144 skipped |
| Filament | 22 passed | 17 passed, 3 skipped |
| Reference | 40 passed, 1 todo | 37 passed, 11 skipped (including the todo) |

PHPStan passes in both packages and both baselines are now empty (78 and 8 entries before). Pint passes in all three.

## Commits

### 1. Nine test files deleted

Approved on 2026-12-21. Each tested code the redesign removes by decision, with no behaviour for a later milestone to restore.

| File | Reason |
| --- | --- |
| `Unit/Exports/XlsformSurveyExportStylesTest.php` | Cell colours of a deleted export |
| `Unit/Http/SubmissionControllerTest.php` | The guest update route is removed (P2). Replaced by `Unit/Http/RemovedRoutesTest.php` |
| `Unit/Jobs/AddMissingChoiceListStringsTest.php` | Back-fill across per-module list copies. The new schema has one list per template |
| `Unit/Jobs/FinishSurveyRowImportTest.php` | The import sweep flag no longer exists |
| `Unit/Jobs/PullSubmissionsFromXlsformTest.php` | Mock-only wiring check |
| `Unit/Migrations/RenameOdkLinkClassNamesTest.php` | Tests a migration of the old schema. There is no in-place upgrade |
| `Unit/Models/EntityDatasetRelationsTest.php` | The name-only join is defect P3. Scenario steps 11 and 13 carry the requirement |
| `Unit/Models/HasXlsformsTest.php` | Lookup-list completion is not in the target design |
| `Unit/Services/OdkUserServiceTest.php` | Per-user Central accounts are out of the first release (P36) |

### 2. Removal of everything bound to the old schema

| Project | Files | Lines |
| --- | --- | --- |
| Core source, routes, seeder | 113 | 10,373 |
| Core migrations | 35 | 1,243 |
| Filament source and views | 62 | 2,689 |
| Reference published migrations and seeder | 36 | 1,265 |

- `FormOwner` is three methods: `isActiveOwner()`, `receivesTemplate(Template)`, `ownerName()`. A host owner model needs no package trait.
- `SubmissionProcessor::process()` takes a `SubmissionChange` value (form, owner, Central id, revision, outcome) instead of a model.
- The current-owner resolver family and the model registry are removed. The core has no ambient tenant.
- The Central client is cut to `authenticate`, `forgetToken`, `createProject`, `updateProject` and `archiveProject`, the last two on scalar ids. C5 rebuilds transport.
- The provider registers a literal command list and no routes or listeners.
- Removed config keys: `models.registry`, `contracts.current_owner_resolver`, `owners.main_type`, `odk.aggregator`, `odk.project-password`.
- Full list of removals in `packages/odk-link-core/UPGRADING.md`.

### 3. Schema

- One table per migration in dependency order. `028_add_odk_cyclic_references` adds the template's current revision pointer and the form's draft and published build pointers, and removes them first on rollback.
- Shared-or-owned tables carry a nullable `owner_id` and a stored generated `owner_key = COALESCE(owner_id, 0)` used in natural unique keys. MySQL allows only `RESTRICT` on a foreign key beside such a column, so no owner foreign key cascades or nulls.
- Identifiers that ODK treats as case-sensitive use `utf8mb4_bin`.
- `odk_operations` has a unique key on subject and `active_lock`, and a check constraint tying a null lock to a finish time.
- Host owner and user tables are resolved from config in `up()` only. Each missing precondition has a named error. No `down()` reads config.
- The core no longer ships the media library migration. The host publishes Spatie's.
- Owner and user keys must be unsigned big integers.

No column diverged from the design. The contract test was written from the design before its first run.

### 4. Models

- Flat `Models` namespace, explicit `$fillable`, casts in `casts()`, JSON defaults through `$attributes`. No global scopes, no soft deletes, no side effects in model events.
- `owner_id` is write-once. `FormBuild` snapshot attributes are immutable. `Operation` has nothing fillable.
- Every model implements `Owned::ownerId()`, returning the owner that governs access: its own, or its ancestor's. Children of a private template are private although they carry no owner.
- 27 morph aliases merged into the morph map without enforcing it. Host models never enter the map. The owner as an operation subject is stored as the literal `odk_owner`.
- Package media collections use one disk resolved by `OdkLinkStorage::disk()`, never the media library's public default. C2b adds the config key and its validation.

## Proof

| Item | Test |
| --- | --- |
| Migrate, roll back, migrate (L54, F39) | Core `Schema/MigrationRoundTripTest`; reference `Feature/Database/PublishedMigrationsTest` |
| Schema is what it says (L53, F39) | Core `Schema/SchemaContractTest` |
| Host not configured at migration time (F39) | Core `Schema/HostTablesTest`, `Schema/HostTablesMigrationTest` |
| Published copies match the package | Reference `Feature/Database/PublishedMigrationsTest` |
| No global unguarding, every column declared (L53) | Core `Unit/Models/GuardingTest` |
| One form per owner per template (D3) | Core `Schema/OwnerKeyTest`, `Unit/Models/FormUniquenessTest` |
| Same-named lists independent (D6) | Core `Unit/Models/ChoiceListIndependenceTest` |
| Generated owner keys | Core `Schema/OwnerKeyTest`, `Unit/Models/OwnerKeyTest` |
| Owner content survives parent deletion | Core `Schema/OwnerContentProtectionTest` |
| Private template descendants (scope part) | Core `Unit/Models/PrivateTemplateTest`, `OwnedTest` |
| Morph aliases | Core `Unit/Models/MorphAliasesTest`, `Architecture/MorphUsageTest` |
| Route absence (P2) | Core `Unit/Http/RemovedRoutesTest`; reference `Feature/RemovedRoutesTest` |
| Command list (P36) | Core `Unit/Console/CommandListTest` |
| Account hooks removed (P36) | Core `Architecture/RemovedClassesTest` |
| An executed Filament action | Filament `Feature/LanguageFixtureActionsTest`, on a test-only resource |

The gate half of the private-template check, denied actions, private downloads, missing contract requirements and the operation checks belong to C2b and C2c.

## Tests kept as expectations

Tests of behaviour a later milestone restores are skipped through `restoreIn($milestone, $ids, $what)`, which gives the searchable message `<ids> – restore in <milestone>: <what>`. Their setup moved from `beforeEach` into the test body, because Pest runs `beforeEach` for skipped tests. The bodies still name old classes and are re-pointed at their milestone.

| Milestone | Call sites |
| --- | --- |
| C2b | 1 |
| C3 | 22 |
| C4 | 3 |
| C5 | 5 |
| C6 | 11 |
| C7 | 1 |
| C8 | 6 |
| C9 | 43 |
| C10 | 3 |
| 7a | 4 |

All 24 scenario steps are skipped. Step 12 is covered by `RemovedRoutesTest`.

**Awaiting a decision**: 36 further cases are skipped through `retireWithApproval()`. They test implementation details or defects of removed code and have no behaviour to restore, but no test is deleted without approval. Find them with `grep -rn "retireWithApproval(" packages/*/tests apps/reference/tests`.

## Differences from the design, now recorded in it

- A `HostNotConfigured` message never contains an `App\` class name, because the shipping-boundary test forbids that string in `src/`.
- The round trip rolls back the package migration path only. Spatie's media migration has no `down()`, and a full reset would drop the host tables the test shows untouched.
- Larastan does not follow the `OwnerColumns` helper, so the 15 models using it declare `owner_id` and `owner_key` in docblocks.
- MySQL refuses to delete a template that points at its current revision. The C2c delete action nulls the pointer first.
- `Operation` overrides `morphInstanceTo()` as well as `newMorphTo()`, or a lazy load of an owner subject fails.
- Factory states `forSubject()` and `forItem()` replace the design's `for()`, which is a framework method.
- `ProjectFactory` defaults to an owned project, since `odk_projects` is unique on `owner_key`.

## Left in place

- Composer dependencies no longer used by any code: core `shiftonelabs/laravel-cascade-deletes`, `kirschbaum-development/eloquent-power-joins`, `staudenmeir/belongs-to-through`, `staudenmeir/eloquent-has-many-deep`; Filament `simplesoftwareio/simple-qrcode`, `filament/spatie-laravel-media-library-plugin`. Dependency changes need approval.
- Config keys nothing reads yet: `storage.xlsforms`, `storage.media`, `odk.platform_project_id`, `odk.url`. C2b replaces the storage keys.
- `packages/odk-link-filament/README.md` still describes the removed resources.

## Not verified

- PHPStan on a fresh clone. Local runs use a long-lived `vendor/`.
- `php artisan migrate:fresh --seed` in the reference app, which would use the developer's `.env` database.

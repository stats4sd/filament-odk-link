# GitHub workflows

Reference guide for everything under `.github/`. Keep this table current when adding or changing a workflow.

| Workflow | Purpose | Trigger | Notes |
| --- | --- | --- | --- |
| `core-ci.yml` | Tests, PHPStan, Pint check and `composer validate` for `packages/odk-link-core` | push to `dev`, PR to `dev`, manual | Jobs: `composer validate`, `tests (PHP 8.4)`, `tests (PHP 8.5)`, `phpstan`, `pint`. `tests (PHP 8.5)` has passed since PR #172 (Laravel Excel 4 / PhpSpreadsheet 5) but is not yet a required check; restructuring step 8 makes it one. The two `tests` jobs run on a MySQL 8.4 service container (see "Test database" below); `phpstan` and `pint` need no database. All run inside the package directory because its `post-autoload-dump` (`testbench package:discover`) only fires when the package is the Composer root. Dependencies are resolved with `composer update --prefer-stable` (highest), so the tracked `composer.lock` is ignored; switch `dependency-versions` to `locked` if CI should honour it. Pint is check-only: run `composer format` locally to fix. PHPStan uses `phpstan-baseline.neon`; new errors must be fixed, not re-baselined. |
| `filament-ci.yml` | Tests, PHPStan, Pint check and `composer validate` for `packages/odk-link-filament` | push to `dev`, PR to `dev`, manual | Copy of `core-ci.yml` with the working directory changed, including the MySQL service (database `odk_link_filament_test`). Jobs: `filament composer validate`, `filament tests (PHP 8.4)`, `filament tests (PHP 8.5)`, `filament phpstan`, `filament pint`, prefixed so they cannot collide with `core-ci`'s required check names. The core is installed through the package's path repository (`../odk-link-core`), so CI tests the core from the same checkout. Resolves dependencies with `composer update` (highest), like `core-ci`. The PHP 8.5 job is not a required check, as in `core-ci`. `filament tests (PHP 8.4)`, `filament phpstan` and `filament pint` are required checks in the `dev` ruleset (since 2026-11-24). |
| `reference-ci.yml` | Tests, Pint check and `composer validate` for `apps/reference` | push to `dev`, PR to `dev`, manual | Jobs: `reference composer validate`, `reference tests (PHP 8.4)`, `reference pint`. Job names carry the `reference` prefix because required status checks match by check-run name across workflows; a job called `pint` here would collide with `core-ci`'s required `pint`. The tests job runs on a MySQL 8.4 service container (database `odk_link_reference_test`) and runs only the default `Feature` suite; the opt-in `Central` suite needs a real ODK Central and never runs in CI. Installs from the committed `apps/reference/composer.lock` (`dependency-versions: locked`) because this is an application, not a library. Caveat: Composer does not re-resolve the path package's `require` on `install`, so after the core's `composer.json` changes, run `composer update stats4sd/odk-link-core stats4sd/odk-link-filament` in `apps/reference` and commit the lock. Strict Composer validation uses an explicit `dev-dev` local path version, mapped by `repositories.options.versions` independently of the checkout branch. No PHP 8.5 job: the package workflows already cover 8.5. `reference tests (PHP 8.4)` is a required check in the `dev` ruleset (since 2026-11-24). |
| `update-changelog.yml` | Prepend release notes to `packages/odk-link-core/CHANGELOG.md` when a GitHub release is published | `release: released` | Commits to `dev`. Uses `release.tag_name` as the version. Assumes every release is the core package; the tag-to-package mapping is revisited in restructure step 7 (subtree split). |
| `dependabot-auto-merge.yml` | Enable auto-merge on Dependabot PRs for minor/patch bumps | `pull_request_target` | Restricted to the `github_actions` ecosystem. Composer bumps need a human review. Repo-level "Allow auto-merge" is currently off, so `gh pr merge --auto` errors and Actions bumps are merged by hand after CI; enable the setting to make this workflow effective. |
| `auto-assign-issues-to-project-board.yaml` | Add every new issue to org project board 10 | `issues: opened` | Needs the `PROJECT_ACCESS_TOKEN` secret (PAT with Projects read/write). If runs fail with `Bad credentials`, the PAT has expired: rotate it in repo settings. |
| `../dependabot.yml` | Dependabot config | weekly | Ecosystems: `github-actions` at `/`, `composer` at `/packages/odk-link-core`, `/packages/odk-link-filament` and `/apps/reference` (minor and patch grouped). |
| Dependabot Updates (GitHub-managed) | Runs the Dependabot checks | weekly, from `dependabot.yml` | No file in repo. |
| CodeQL (GitHub default setup) | Code scanning | push to `dev`, weekly schedule | No file in repo. PHP is not a CodeQL language, so this scans JS and Actions only. |

## Test database

Since Part C milestone C1 every `tests` job runs against MySQL 8.4 with foreign keys enforced, not SQLite. The convention is the same in all three workflows and in each suite's PHPUnit config:

| Variable | CI value | Notes |
| --- | --- | --- |
| `DB_CONNECTION` | `mysql` | |
| `DB_HOST` | `127.0.0.1` | The service publishes port 3306 to the runner. |
| `DB_PORT` | `3306` | |
| `DB_DATABASE` | `odk_link_core_test`, `odk_link_filament_test`, `odk_link_reference_test` | One per suite, created by the service's `MYSQL_DATABASE`. |
| `DB_USERNAME` | `root` | |
| `DB_PASSWORD` | empty | The service sets `MYSQL_ALLOW_EMPTY_PASSWORD`. |

- The service is `mysql:8.4` with a `mysqladmin ping` health check; the job's steps start only once it is healthy.
- The variables are set at job level, so they override the non-forced `<env>` defaults in `phpunit.xml.dist` (packages) and `phpunit.xml` (reference app). The same defaults let a developer run each suite against a local MySQL with no extra setup beyond creating the database.
- `pdo_mysql` is in the `setup-php` extension list of each tests job.
- `phpstan` jobs have no service: Larastan reads the migration files (`databaseMigrationsPath`) and never connects.
- Job names are unchanged, so the required checks still match.

## Planned, not yet present

Restructure roadmap steps 6 and 7 (see `RESTRUCTURING.md`): a published-UI drift check, and `split.yml` for the subtree split to the read-only repos on tag. For a per-package suite copy `core-ci.yml`, change both `defaults.run.working-directory` and `env.PKG`, and prefix the job names so they cannot collide with checks the ruleset already requires.

## Repo settings that the workflows depend on

- Ruleset "Tests Pass" on the default branch (`dev`): requires `tests (PHP 8.4)`, `phpstan` and `pint`, strict up-to-date policy, blocks deletion and force-push. In place since 2026-09-08. Direct pushes to `dev` are rejected; use a PR.
- "Allow auto-merge" (repo setting) is off. Turn it on if Dependabot Actions bumps should merge without a click.
- `PROJECT_ACCESS_TOKEN` secret for the issue auto-assign workflow. Rotated 2026-09-08.

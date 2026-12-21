# CLAUDE.md

Monorepo for the ODK Link packages and their reference host application. See [RESTRUCTURING.md](RESTRUCTURING.md) for the current shape, the target end state and the roadmap; keep its Status line and roadmap checkboxes current when a step lands.

# Code Project Working Patterns

Follow the working patterns in @.claude/code-project-working-patterns.md

# Layout

| Path | What | Guidance |
| --- | --- | --- |
| `packages/odk-link-core/` | Headless Laravel core (`stats4sd/odk-link-core`, namespace `Stats4sd\OdkLink\Core`): models, ODK Central client, jobs, migrations, config. No Filament or Livewire installed. Own `composer.json`, `vendor/`, Pest + Testbench suite, PHPStan, Pint. | [packages/odk-link-core/CLAUDE.md](packages/odk-link-core/CLAUDE.md) |
| `packages/odk-link-filament/` | Filament UI (`stats4sd/odk-link-filament`, namespace `Stats4sd\OdkLink\Filament`): `OdkLinkAdmin` plugin (registers no resources, pages or widgets until the runtime UI is rebuilt), the Filament operation notifier, CSS. Requires the core by path. Own `composer.json`, `vendor/`, Pest + Testbench suite, PHPStan, Pint. | [packages/odk-link-filament/CLAUDE.md](packages/odk-link-filament/CLAUDE.md) |
| `apps/reference/` | Thin Laravel 13 + Filament 5 host app consuming both packages by Composer path repo. Owns `Team` and `User`, an `admin` panel with the `OdkLinkAdmin` plugin, and a tenant `team` panel. Manual test surface and UI test host. | [apps/reference/README.md](apps/reference/README.md), [apps/reference/CLAUDE.md](apps/reference/CLAUDE.md) |
| `.github/workflows/` | Per-package CI. | [.github/workflows/README.md](.github/workflows/README.md) |
| `composer.json` (root) | Workspace shell. Delegates `test:*`, `analyse:*`, `format:*`, `install:*` scripts to the package and app directories. Not published. |  |

# Commands

Run from the repo root. Each delegates into the right directory; per-directory `vendor/` is intentional (see RESTRUCTURING.md, Decisions). Script names are in the root `composer.json`.

Each package suite must run inside its own directory, never against the root `vendor/`: their `post-autoload-dump` (`testbench package:discover`) only fires when the package is the Composer root.

# Conventions that span directories

- Root `.gitignore` patterns are mostly unanchored (`vendor`, `node_modules`, `build`) and apply to every nested directory. `phpunit.xml` is anchored to `packages/*/` so the reference app can commit its own. `testbench.yaml` is not ignored: each package commits one registering its own service provider, because on a fresh checkout Larastan otherwise boots without it and infers different types than a long-lived local `vendor/` (views, command signatures). Local PHPStan cannot catch this class of failure; check it in a fresh clone.
- A long-lived local `vendor/` can also hide a missing `APP_KEY`: `vendor/orchestra/testbench-core/laravel/.env` may hold a generated key that a fresh CI install lacks, so tests that encrypt (rendering Livewire or Filament pages, sessions) pass locally and fail in CI with `MissingAppKeyException`. The odk-link-filament `TestCase` pins `app.key` in `getEnvironmentSetUp()` (copy this into core if its tests start encrypting); to reproduce CI locally, temporarily move that `.env` aside and run the suite.
- The reference app holds published copies of the package config and migrations. When the core adds a migration, re-publish in the app (`php artisan vendor:publish --tag=odk-link-migrations`) and commit the new file. See the app README for the ordering caveat.

===

<laravel-boost-guidelines>
Hand-maintained. Derived from the `boost:install` output for a copy of `apps/reference`, then split: rules that hold in every directory are here, rules that only hold inside the host app are in [apps/reference/CLAUDE.md](apps/reference/CLAUDE.md). The root `boost.json` has guidelines and skills switched off, so `boost:update` at the root does not rewrite this block. The refresh procedure is in [docs/change-logs/2026-12-21-boost-mcp.md](docs/change-logs/2026-12-21-boost-mcp.md).

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This repository holds two Laravel packages and one Laravel host application, all on PHP 8.4. Each has its own `composer.json` and `vendor/`. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version from inside the directory you are working in (`packages/odk-link-core`, `packages/odk-link-filament` or `apps/reference`):
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.

## Skills Activation

This project has domain-specific skills in `.agents/skills/` (linked into `.claude/skills/`). You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

| Skill | Activate when working in | Matched requirement |
| --- | --- | --- |
| `spatie-laravel-php` | Every directory, for any PHP or Blade | Project coding standard |
| `spatie-security` | Every directory, for security-relevant work | Project coding standard |
| `laravel-best-practices` | Every directory, for Laravel PHP code | `illuminate/contracts ^13`, `laravel/framework ^13` |
| `testing-best-practices` | Every directory, before writing or reviewing tests | `pestphp/pest` |
| `filament-development` | `packages/odk-link-filament`, `apps/reference` | `filament/filament ^5` |
| `tailwindcss-development` | `packages/odk-link-filament` (CSS and Blade classes) | `tailwindcss ^4.1` in its `package.json` |
| `medialibrary-development` | `packages/odk-link-core`; `packages/odk-link-filament` through the Filament media library plugin | `spatie/laravel-medialibrary ^11` |
| `laravel-excel` | `packages/odk-link-core` | `maatwebsite/excel ^4` |
| `laravel-permission-development` | `apps/reference` only; the packages do not require it | `spatie/laravel-permission ^8.5` |
| `infer-conventions` | Only when the user runs it | |

## Conventions

- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the dependencies of a package or of the reference app without approval.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server. It is launched from the repository root with `php vendor/bin/testbench boost:mcp`, so it boots the root Testbench skeleton, not `apps/reference`: its database, log and error tools do not see the reference app.
- Use `search-docs` as described below.
- For the reference app's database, logs and routes, use the commands in [apps/reference/CLAUDE.md](apps/reference/CLAUDE.md).

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Inside a package there is no `artisan`. Run commands through Testbench from the package directory: `vendor/bin/testbench list`, `vendor/bin/testbench [command] --help`.
- Inside `apps/reference`, use `php artisan`.
- `make:` commands only write into a real application. In a package, create the file by hand next to its siblings.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'` in `apps/reference`, `vendor/bin/testbench tinker --execute 'Your::code();'` in a package.
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel rules ===

# Laravel

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

## Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property.
- When creating new models, create useful factories for them too.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes. Run it from inside each directory you changed (`packages/odk-link-core`, `packages/odk-link-filament`, `apps/reference`): each has its own Pint install, and the two packages have their own `pint.json`.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- Every suite uses Pest: version 4 in the two packages, version 5 in `apps/reference`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval.

## Running Tests

- Run the narrowest set of tests that covers the change. From inside the directory under test, pass a file path or `--filter=testName` to `vendor/bin/pest`.
- Rerun a test after each change to it.
- Run a whole suite with the root scripts: `composer test:core`, `composer test:filament`, `composer test:reference`.

=== spatie/guidelines-skills/core rules ===

# Project Coding Guidelines

- This codebase follows Spatie's coding guidelines.
- Always activate the `spatie-laravel-php` skill when writing, editing, reviewing, or formatting Laravel or PHP code.
- Always activate the `spatie-security` skill when configuring security, signing commits, reviewing authentication, or setting up servers and databases.

=== spatie/laravel-medialibrary rules ===

## Media Library

- `spatie/laravel-medialibrary` associates files with Eloquent models, with support for collections, conversions, and responsive images.
- Always activate the `medialibrary-development` skill when working with media uploads, conversions, collections, responsive images, or any code that uses the `HasMedia` interface or `InteractsWithMedia` trait.

=== maatwebsite/excel rules ===

# Laravel Excel

- Use `maatwebsite/excel` for spreadsheet exports, imports, queued spreadsheet work, CSV handling, and PhpSpreadsheet integration.
- Prefer explicit export/import classes with package concerns over ad-hoc spreadsheet generation in controllers, jobs, or commands.
- Activate the `laravel-excel` skill when working with `Excel::` facade calls, export/import concerns, queued imports/exports, validation, CSV settings, styling, events, formulas or charts.
- For large datasets, prefer `FromQuery` with queued exports or `WithChunkReading` and `WithBatchInserts` for imports.
- Test spreadsheet behavior with `Excel::fake()` when asserting dispatch/download/store/import intent, and inspect generated files only when cell contents, formatting, sheets, or writer behavior must be proven.

</laravel-boost-guidelines>

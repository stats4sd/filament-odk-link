# CLAUDE.md

# Guidelines

The project working patterns are included from the root [CLAUDE.md](../../CLAUDE.md) (`.claude/` lives at the monorepo root, not in this package).

# Project-Specific:

## Commands

```bash
composer analyse                    # PHPStan / Larastan (level 4, scans src + database). New errors must be fixed, not added to phpstan-baseline.neon
```

## State

Part C milestone C2a removed everything bound to the old schema: models, migrations, jobs, imports, exports, events, listeners, commands and the guest route. The package is empty but bootable. The rebuild (27 `odk_` tables, models, authoriser, operations, import, deploy, pull, export) is tracked in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md) and the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md). Removed public API is listed in [UPGRADING.md](UPGRADING.md).

## Configuration & host-app contract

All behaviour is driven by [config/odk-link.php](config/odk-link.php) (env-backed). The package does **not** ship the form-owner or user models — the host app supplies them:

- `ODK_FORM_OWNER_MODEL` (no package default) — the tenant/owner model. It **must** implement `FormOwner` (`isActiveOwner()`, `receivesTemplate(Template)`, `ownerName()`). No package trait is needed.
- `ODK_USER_MODEL` (no package default) — an Eloquent model implementing `PlatformUser`, normally using Laravel `Notifiable`.
- `ODK_URL`, `ODK_USERNAME`, `ODK_PASSWORD`, `ODK_PLATFORM_PROJECT_ID` — credentials for the single "platform" account on ODK Central.
- `contracts.submission_processor`, `contracts.role_resolver` and `contracts.operation_notifier` resolve container-injected host services through `Support\ConfiguredContracts`. Populated legacy static callback settings are rejected. There is no ambient current owner.

`getCommands()` and `getMigrations()` in `OdkLinkCoreServiceProvider` are literal lists (both empty until the next C2 stages; `odk-link:install` comes from `hasInstallCommand()`). When adding a migration or command, add both the file and its entry. The provider registers no routes or listeners and must not query a model in `register`/`boot`.

## Architecture

### No UI in this package
- This package is headless: no `Filament\`, `Livewire\` or view code, and Filament is not installed in its `vendor/`. `tests/ArchTest.php` and PHPStan (class-not-found) enforce it.
- The Filament UI lives in [`packages/odk-link-filament`](../odk-link-filament/CLAUDE.md). It uses its own namespace, `Stats4sd\OdkLink\Filament\`.

### What is left
- `Contracts/`: `FormOwner`, `PlatformUser`, `SubmissionProcessor` (takes a `Support\SubmissionChange`), `RoleResolver`, `OperationNotifier`.
- `Support/`: configured model and contract resolution, notification recipients and the operation notification pipeline (no producer until C2c).
- `Models/Template.php`: a placeholder the C2a models stage completes.
- [OdkLinkService](src/Services/OdkLinkService.php), a singleton: the ODK Central session (`authenticate`, `forgetToken`; token cached as `odk-token` for 20h) and `createProject`, `updateProject`, `archiveProject` on scalars. C5 rebuilds the client; do not type these methods to a model.
- `Imports/XlsImport`, `XlsformValidationHelper::validateTypeOrOther`, `HelperService` (two pure helpers): kept for their tests, replaced by C3.

## Conventions

- No model `booted()` side effects, global scopes or ambient owner in new code (design section 3.1).
- A test of behaviour a later milestone restores is kept as a skipped expectation with `restoreIn('<milestone>', '<ids>', '<what>')` from `tests/Pest.php`; a test proposed for deletion uses `retireWithApproval()`. Pest runs `beforeEach` for skipped tests, so their setup lives in an `arrange…()` function called from the test body.

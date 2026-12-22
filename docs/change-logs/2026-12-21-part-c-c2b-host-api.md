# Part C, C2b: host API

Second of three PRs for [C2 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c2-fresh-schema-contracts-permissions-and-operations), implementing [section 4 of the C2 design](../plans/2026-12-21-part-c-c2-implementation.md#4-host-api-c2b). Branch `part-c/c2b-host-api`, stacked on `part-c/c2a-schema-and-models`.

## Outcome

A host that has done only the documented setup boots, and is denied everything until it grants something.

| Suite | Before | Now |
| --- | --- | --- |
| Core | 809 passed, 144 skipped | 1,031 passed, 143 skipped |
| Filament | 17 passed, 3 skipped | 20 passed, 3 skipped |
| Reference | 37 passed, 11 skipped | 127 passed, 11 skipped |

PHPStan passes in both packages with empty baselines. Pint passes in all three.

## Changes

### Authorisation

- `Authorization\AccessGate` is the single entry point. In order: it derives the owner from the row through `Owned::ownerId()`; throws `OwnerMismatch` when a caller names a different owner; throws `OwnerInactive` for a change on an inactive owner; allows a system actor; otherwise asks the host's `OdkLinkAuthorizer`.
- Nine abilities (`Authorization\Ability`) and two kinds of access (`View`, `Change`). The request tells the host which owner's content is touched, so a platform-scope answer is never reused for a team's content.
- Default `DenyAllAuthorizer`. `GateAuthorizer` is opt-in, because a host's blanket `Gate::before` would silently grant edits on team content.
- `OperationType::ability()` maps each operation type to its ability.
- `OdkLinkAdmin::authorizer()` sets the same container binding from the panel.

### Boot validation

- `Host\HostConfiguration` checks the configuration without touching the database and reports every problem together: owner and user models, their contracts and key types, each contract binding, the storage disk, and legacy config keys.
- Outside the console it throws at boot. In the console nothing throws at boot, so `odk-link:install` and `vendor:publish` work on an unconfigured host; every package command and migration asserts instead.
- `odk-link:check` adds the database and service checks (host tables, media table, package tables, languages, Central settings, queue driver) and exits 1 on any error.

### Languages

`odk-link:install-languages` installs 183 ISO 639-1 languages from `resources/data/languages.php` plus `odk-link.languages.additional`. It canonicalises tags, never deletes, and a second run changes nothing. `--refresh-names` updates names. `odk-link:install` runs it after migrating.

### Private files

- One disk, `odk-link.storage.disk`, validated as existing and not public. `OdkLinkStorage::disk()` also refuses a missing or public disk at run time.
- `GET {prefix}/files/{uuid}` (`odk-link.files.download`) and the headless `Actions\DownloadFile` are the only way a package file leaves the disk. Both pass the gate first. Media of any other model or collection is a 404.
- No public or temporary URL is generated anywhere; an architecture test forbids the calls.

### Contracts and config

- `RoleResolver` is renamed `AdministratorResolver` (`contracts.administrators`), `EmptyRoleResolver` becomes `NoAdministrators`.
- Config added: `contracts.authorizer`, `contracts.administrators`, `storage.disk`, `routes.*`, `languages.additional`. Removed: `contracts.role_resolver`, `storage.xlsforms`, `storage.media`, `odk.base_endpoint`.
- Commands: `odk-link:install`, `odk-link:install-languages`, `odk-link:check`.

### Reference app

`ReferenceAuthorizer` decides by scope and access, through permissions rather than role names:

| Scope | View needs | Change needs |
| --- | --- | --- |
| Platform | `access admin panel` | `manage platform forms` (new, `Super Admin` only) |
| A team's content | `access admin panel`; or membership with `view team forms` or `manage team forms`; or `edit team content` | membership with `manage team forms`; or `edit team content` |

`edit team content` is the explicit grant of D27–28. It is seeded with no role holding it.

| Profile | Own team (view, change) | Other team | Platform |
| --- | --- | --- | --- |
| Platform admin | yes, no | yes, no | yes, yes |
| Panel admin | yes, no | yes, no | yes, no |
| Team manager | yes, yes | no, no | no, no |
| Team member | yes, no | no, no | no, no |

`bootstrap/app.php` now redirects guests to the admin login. The app has no `login` route, so a guest on the download route got a 500 without it. This is a host requirement and is documented.

## Proof

| Item | Test |
| --- | --- |
| Missing contract requirements (F31, L74) | Core `Unit/Host/HostConfigurationTest` |
| Boot without manual seeding (L74) | Core and reference `Smoke/FreshInstallTest` |
| Denied actions (L82) | Core `Unit/Authorization/AccessGateTest`, `GateAuthorizerTest` |
| Private template descendants, gate part (L82) | Core `Unit/Models/PrivateTemplateTest` |
| Read-only admin and edit grant (D27–28) | Reference `Feature/Authorization/ReferenceAuthorizerTest` |
| Private downloads (L84, P30) | Core `Unit/Http/DownloadFileTest`, `Unit/Storage/PrivateDiskTest`, `Architecture/PrivateFilesTest`; reference `Feature/Http/DownloadFileTest` |
| Command list (L84) | Core `Unit/Console/CommandListTest` |
| Same protections in later features | Core `tests/Support/GuardedActionExpectations.php`: `expectGuarded()` runs a call as an ungranted user, another team's user, with a forged owner and against an inactive owner |

Removing the gate call from `DownloadFile` fails 45 tests; passing a null owner in the access request fails 44.

## For a reviewer to check by hand

- **Shared row with a named owner.** When the subject has no owner (a shared template's choice) and the caller names one, the gate treats it as that owner's request. This is what lets a team hide a shared choice. The host still decides for that owner, and a subject that has an owner can never be claimed by another.
- **`allows()` throws on a forged owner** instead of returning false. Screens must pass the subject, not a guessed owner.
- **Console processes are not validated at boot.** Queue workers and the scheduler rely on the disk failing closed and on commands, migrations and (from C2c) jobs asserting.
- **Storage follow-up (2026-12-22)** The reference app now uses a dedicated `odk-link` disk with `serve => false`. The core README recommends this layout for hosts. The package default remains `local`.
- **A host `Gate::before` super-admin rule** would override the read-only admin pattern in an authoriser built on `can()`. The reference app has none.

## Differences from the design, now recorded in it

- `Actor::platformUser()` replaces `Actor::user()`, which would clash with the static constructor.
- `contracts.operation_notifier` stays `null` in config so the Filament provider's default still applies.
- `HostConfiguration` is static. `HostTables` asserts the whole configuration, so a static problem stops the first migration that needs a host table.
- Larastan needs `parseModelCastsMethod: true` to read `casts()`.
- The operation `input` download asks the gate about the operation's subject only.

## Not verified

- `odk-link:check` was not run against a real host database, only in the suites.

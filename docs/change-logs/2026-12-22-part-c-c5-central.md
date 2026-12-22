# Part C, C5: the ODK Central client, projects, app users and form access

Implements [C5 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c5-central-client-and-provisioning) under [its implementation design](../plans/2026-12-22-part-c-c5-implementation.md). Two stacked PRs: `part-c/c5a-central-client` and `part-c/c5b-app-users`.

## Outcome

The package talks to ODK Central through one request path with timeouts, bounded retries of reads, one re-authentication and typed failures. A template's workbook is checked on ODK Central before it is imported. An owner gets its project the first time something needs it, and its app users: one shared app user that reaches every published form of the owner, and one per enumerator limited to named forms. No app user is given a role on a project. Nothing is built, deployed or published yet, so no form is assigned on ODK Central before C6.

**C5 was built against the fake and then run against a real ODK Central.** When C5a and C5b were built no credentials were available, so every package test of C5 runs against `FakeOdkCentral` (and, in the reference app, its own `FakedCentral`), with the concurrency cases on two MySQL connections. On 2026-12-22 the real-Central steps of section 9.5 of the design were written and run against a local ODK Central v2026.3.1: 20 tests pass, and the Central fixtures of C5 are recorded from that run. See "Verified on ODK Central" below.

| Suite | Before C5 | After C5a | After C5b | After the real-Central run |
| --- | --- | --- | --- | --- |
| Core | 2,252 passed, 75 skipped | 2,507 passed, 74 skipped | 2,639 passed, 73 skipped | 2,642 passed, 73 skipped |
| Filament | 25 passed, 1 skipped | 25, 1 | 25, 1 | 25, 1 |
| Reference | 178 passed, 7 skipped | 179, 7 | 196, 7 | 199, 7 |
| Reference, `Central` suite (opt-in) | 1 written, never run | 1, never run | 1, never run | 20 passed |

The C5a column is the C5b result less the tests C5b added. PHPStan passes in both packages with an empty baseline. Pint passes in the three directories. No migration was added. No `restore in C5` skip remains.

## C5a: transport, the workbook check, projects

- `Central\CentralClient` and `Central\CentralSessions` are the only senders of a request (`Architecture/CentralTransportTest`). Every request has a connect and a total timeout; a `GET` is sent up to three times after a connection failure, a timeout, 408, 502, 503, 504 or a short 429; a write is sent once; a 401 signs in again once and repeats the request (L88, P20).
- The session token is cached encrypted, one per server and account, so a token is never used for another endpoint (P6). `Services\OdkLinkService` and the cache key `odk-token` are gone.
- Every failure is `Exceptions\CentralRequestFailed` with a `Central\CentralFailure`, ODK Central's own status, code and message, and `outcomeUnknown` for a write that may have happened. No password, session token or app-user token reaches an exception or the one log line per failure.
- Typed endpoints hold every URL: `ProjectsEndpoint`, `FormsEndpoint`, with `RemoteProject` and `RemoteForm`.
- `Central\CentralWorkbookChecker` converts a workbook on a draft-only form in the platform's project. An import whose workbook was not checked fails with `central_check_unavailable`: the issue `central_check_skipped` is removed (P21, client half).
- `Central\ProjectProvisioner` and `Actions\EnsureProject`: a project is made on the first request and found again after, by a marker in its description when the local write was lost. A lost answer is followed by one read, never a second `POST`. A recorded project that is gone is refused, not recreated. `Support\ProvisioningLock` (a MySQL named lock) serialises per owner; the unique keys and a guarded update are the guarantee (L87, P22). Creating an owner calls nothing.
- `odk-link:check` gained `central.sign_in`, `central.platform_project` and `central.http_timeouts`.

## C5b: app users and form access

- `Central\AppUsersEndpoint` and `Central\AssignmentsEndpoint` with `RemoteAppUser`. `AssignmentsEndpoint` has only form routes and no role parameter: the role is the system name `app-user` on one form, so nothing can make an app user a manager of a project (P1).
- `Central\AppUserProvisioner`: `shared()` gives the one live shared app user of an owner's project, `enumerator()` one per display name, `revoke()` ends one. An app user that ODK Central made and the platform did not record is found again by its display name and adopted with the listed token; a lost answer is followed by one read; two callers converge on one row through the unique `shared_key` and a guarded update. A shared app user revoked on ODK Central by hand is replaced.
- `Central\FormAccess::sync()` is the one place an assignment is made or removed. It asks nothing for an unpublished form, reads ODK Central's assignments, assigns what is missing, records `central_assigned_at`, removes what the platform no longer wants, and leaves and logs an actor it does not know. C6's publish calls it as its access step.
- Actions under `appUsers.manage`: `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser` (Change) and `ReadAppUserCredential` (View). `RevokeAppUser` tells ODK Central first, then stamps the row, clears the token and removes the form rows.
- `Central\AppUserCredential` gives the server address, the settings ODK Collect reads and the QR payload (JSON, zlib-compressed, base64). It has no array, JSON or string form. `->token` is read only in `Central\` and `ReadAppUserCredential` (`Architecture/AppUserTokenTest`).
- `Exceptions\AppUserRefused` with sentences in the new `resources/lang/en/access.php`.
- The P1 case of the old `OdkProjectServiceTest` is restored as `AppUserProvisionerTest` "creates the app user without giving it a role on the project".
- Reference app: `tests/Feature/Access/AppUsersTest.php` runs the actions on the four seeded profiles (the team's manager may; the member, the platform admin and another team's panel admin may not; all four may read a credential).
- Ledger: L87 and L88 name their passing tests, and what ran on ODK Central. L91 stays open for C6.

## Decisions taken during implementation

The design's "As built in C5a" and "As built in C5b" lists are the full record. The ones that change behaviour:

- Only ODK Central's own `404.1` and `409.3` are read as an answer. A 404 without the code (a proxy) is a failure.
- "Revoked on ODK Central" includes an app user that is still listed and has no token, which is what "Revoke access" there leaves. Such an app user is never adopted.
- `EnsureAppUser` asks ODK Central only about forms not yet recorded as assigned.
- A sync, a change of an app user's forms and a revocation hold the owner's provisioning lock, so they can refuse with `provisioning_busy`.
- The actions call no endpoint: revocation is `AppUserProvisioner::revoke()` and taking a form away is `FormAccess::withdraw()`.

## Verified on ODK Central

Run on 2026-12-22 against ODK Central v2026.3.1 (local, Docker) with `cd apps/reference && vendor/bin/pest --testsuite=Central`. The design's "As verified on ODK Central" list is the full record.

- **Added to the reference app:** `SessionRecoveryTest` (2 tests), `ProjectProvisioningTest` (4), `WorkbookCheckTest` (6) and `AppUserAccessTest` (7) in `tests/Central`, beside the smoke step; `CentralSandbox::configurePackage()`, `track()`, `disposableProjects()`, `dropSession()`, `publishForm()`, `projectAssignments()`, `formAssignments()`, `appUsers()`, `submissionCount()`, `asAppUser()`, `submitAsAppUser()` and `version()`; `Support/CentralExchanges` (the requests a test sent, and the cleaned recording of answers under `ODK_E2E_RECORD_DIR`); `Support/XlsForm` (small workbooks). The `Central` block of `tests/Pest.php` refreshes the MySQL test database, points the package at the server with the sandbox's project prefix, and deletes every project the test or the package created. `tests/Feature/CentralSandboxTest.php` gained three cases: a tracked project without the prefix is not deleted, only prefixed projects are named, and a recorded answer holds no token, session, account or host name.
- **Passed with no change to `src/`:** session recovery for a read and a write; one project per owner, adoption by the marker, `project_missing_on_central`; the check form created, never published and its draft replaced; 400.15 and 400.16 read as designed; 409.3 and 404.1 read as done for a repeated assignment and removal; an app user limited to its forms, with no role on the project; revocation at once; the shared app user replaced after "Revoke access", which leaves it listed with a null token.
- **The template fixtures were wrong.** ODK Central refused `template-v1.xlsx` with 400.15: a choice name twice in one list (once per region) needs `allow_choice_duplicates` in the settings sheet. Both template fixtures now have it. With it, ODK Central passes the workbook with one warning, about the regional language `French - Senegal (fr-SN)`.
- **The fake was wrong in five shapes, and follows the server now:** a project is described in three ways (created with `acteeId`, listed with `verbs`, read with neither) and `archived` is null until it is archived; a new app user is answered with `csrf` and `expiresAt`; 409.3 carries `details.table` and a repeated assignment names `acteeId`; a form that has only a draft answers `GET …/forms/{id}` with that draft's version and draft token; a draft has no `enketoOnceId`.
- **Fixtures recorded,** with synthetic values and never a real token: `session`, `success`, `project`, `project-read` (new), `projects-list`, `app-user`, `app-users-list`, `form-assignments`, `form-assignments-by-role`, `form-draft`, `problem-400.15`, `problem-400.16`, `problem-403.1`, `problem-409.3`, and the messages of `problem-401.2` and `problem-404.1`. `FakeOdkCentralShapeTest` has a case for each.
- **Learned, nothing changed:** a 400.16 keeps nothing, so a template whose workbook always warns never has a check form; a submission to a form an app user was not given is refused with 401 on the OpenRosa route, where REST routes answer 403.1; a published form has one assignment ODK Central made itself, which `…/assignments/app-user` does not list.

## Owed

- **What a running ODK Central cannot show.** A stopped or slow server, a 5xx, a lost answer and the bounded retries of a `GET` need a proxy in front of ODK Central; parallel first requests are proved on two MySQL connections. All are proved against the fake only.
- **Not tried on ODK Central:** an account that is not an administrator, an archived project, `ODK_PLATFORM_PROJECT_ID`, and `workflowWarnings` in a 400.16.
- **For C6.** Carry `allow_choice_duplicates` from the template's settings into every build. Form access on a form the package itself published: the final proof of L91, with an actual publish.

## Left for later milestones

- Building, deploying and publishing a form, and calling `FormAccess::sync()` from the publish: C6.
- Entity lists: C8. Pulls, closing forms, renaming or archiving a project: C9.
- Screens, and drawing the QR image: step 7.

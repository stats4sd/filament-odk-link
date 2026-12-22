# Part C, milestone C5: implementation design

**Status**: Completed

Change log: [docs/change-logs/2026-12-22-part-c-c5-central.md](../change-logs/2026-12-22-part-c-c5-central.md).

C5a (the transport, the workbook check, projects) and C5b (app users, form access and their actions) are built, with the package tests of section 9.3, the restored skips of 9.4, the reference-app tests and the docs. The real-Central steps of section 9.5 were then written and run on 2026-12-22 against a local ODK Central v2026.3.1, and the fixtures of section 9.2 recorded from it: see "As verified on ODK Central" below. **Not shown on a real ODK Central:** a stopped or slow server and a lost answer (they need a proxy), and parallel first requests. L87 and L88 are recorded in the ledger with what ran; L91 stays with C6.

**As built in C5a.** Where this list and the body differ, this list is what the code does.

- **Two helper classes the body does not name.** `Central\CentralTimeouts` reads `odk.http.*` with its defaults in one place. `Central\CentralExchange` holds the retry rule and builds and logs the typed failure, shared by `CentralClient` and `CentralSessions`; it sends nothing itself, so `Http::` is still only in those two (`Architecture/CentralTransportTest`).
- **`CentralRequestFailed` carries more than section 3.3 lists.** `centralDetails` (the `details` of ODK Central's problem, needed for the text of a 400.15 and the warnings of a 400.16), `central()` (status, code and message as stored on an operation), `isNotFound()`, `isAlreadyExists()` and `missingKey()` (a 2xx without a key the platform needs is `central_unexpected_response`). ODK Central's code is kept as text exactly as it was written (`'409.3'`, `'400.10'`), read from the raw body, because a decoded float loses a trailing zero.
- **The transport exception is not attached as `previous`.** Its message carries the full URL and query string, which is where an app-user token travels. The one log line carries a `reason` with every address removed and the secrets redacted.
- **Only ODK Central's own 404 is swallowed.** `find()`, `draft()` and `delete()` treat a 404 as "not there" only when the code is `404.1`. A 404 without it (a proxy, a wrong base URL) is `central_not_found`, so a misrouted request cannot read as "the project is gone" and lead to `project_missing_on_central` or a second form.
- **`FormsEndpoint::replaceDraft()` returns nothing.** ODK Central answers `{"success": true}` to it, not a form.
- **`RemoteProject` requires `id` and `name`, `RemoteForm` requires `xmlFormId`.** Every other key is optional, so a field ODK Central adds or omits does not break a read. `archived` is true only for a literal `true`.
- **A 429 waits the longer of its `Retry-After` and the backoff** before the next attempt of a `GET`.
- **Endpoints are resolved when a request is about to be made.** The container binding of `CentralConnection` is `required()`, which throws on an unconfigured host, so `ProjectProvisioner` and `CentralWorkbookChecker` call `app(ProjectsEndpoint::class)` and `app(FormsEndpoint::class)` at the point of use. Both stay constructible without ODK Central, which the import of an unconfigured host needs to reach `NotConfigured`.
- **`central.platform_project` has two messages under the one code**: the configured project is not on ODK Central, or it is already the project of an owner (the duplicate key of step 5.3.5).
- **`central.sign_in` covers every failure of the check's two requests**, the read of the platform project included (a 403 or an outage there is also "ODK Central could not be used with the platform's account"). The message names the failure code. Only a clean "no such project" is `central.platform_project`.
- **`odk-link:check` reaches ODK Central from `HostEnvironment::problems()`**, so anything that calls that method does. `HostConfiguration` (provider boot, jobs) does not. Tests that run the check with ODK Central configured fake it.
- **A failed check that was refused, not failed, carries only a message.** When the platform project cannot be ensured for a reason that is not a request failure (`project_archived`, `central.platform_project`), the result is `Unavailable` with `central: ['message' => …]`.
- **`Unreachable` has an empty `central` detail** (`[]`, not null): there is no status, code or message to store.
- **Tests of section 9.3.** `ConcurrentProvisioningTest` cannot show "the second caller waits and returns the first's row" on one thread: it shows the second caller refused with `provisioning_busy` while the first is inside its `POST` and then finding the first's row, and it shows "two first callers converge" with the lock replaced by one that does not hold, which is the case the guarded update exists for. Its app-user half is C5b. `EndpointsTest` covers `ProjectsEndpoint` and `FormsEndpoint` only. The host checks have their own file, `Unit/Host/CentralAccountCheckTest`.
- **`FakeOdkCentral`.** Beyond section 9.1 it gained `answerNext()` (a raw body and headers, for a 429 with `Retry-After` and a 200 that is not JSON), and a session it opens now ends a day after the application's clock, not the fake's own, so a client's cache lifetime can be tested. `coreSourceFiles()` moved from `RemovedClassesTest` to `tests/Support/SourceFiles.php`.
- **Old tests (section 9.4).** `OdkLinkServiceTest` is deleted (its three cases are in `CentralSessionsTest`). `OdkProjectServiceTest` keeps its skipped P1 case for C5b; its `updateProject` and `archiveProject` cases, which passed against the removed service, are kept as skipped expectations for C9 (`ArchiveOwner`; open question 6 for the rename) because C5 builds neither call. `OdkFormServiceTest` lost its three C5 cases to `EndpointsTest`. Step 23 is split as the table says.
- **Reference app.** The test that an import with `ODK_URL` unset fails is in `tests/Feature/Templates/ImportTemplateTest.php`; `tests/Feature/Access` arrives with C5b. `tests/Central` is unchanged.
- **Also updated**: the `central_check_skipped` row in section 3.2 of the C3 design and the three precondition rows in section 4.3 of the C2 design.

**As built in C5b.** Where this list and the body differ, this list is what the code does.

- **The actions call no endpoint.** Section 6.3 has `RevokeAppUser` call `AppUsersEndpoint::revoke()` and `SetAppUserForms` call `unassign()`. The mechanics are in `Central\` instead: `AppUserProvisioner::revoke(AppUser)` (ODK Central first, then the one transaction) and `FormAccess::withdraw(AppUser, Form)` (unassign, then delete the row). The two actions authorise, check and call them. This keeps every write of a token inside `Central\`, and `FormAccess` stays the one place an assignment is made or removed.
- **The provisioning lock is held wider than section 6 says.** `FormAccess::sync()` and `withdraw()`, `AppUserProvisioner::revoke()` and the body of `SetAppUserForms` hold the owner's `ProvisioningLock`, so a sync, a change of forms and a revocation for one owner never interleave. Any of them can therefore refuse with `provisioning_busy`. In `AppUserProvisioner` the lock is held around `ProjectProvisioner::ensure()` as well (section 5.1), and the owner, its being active and the connection are checked before the lock is waited for.
- **"Revoked on ODK Central by hand" has two forms.** Step 3 of 6.1 covers an app user that is no longer listed. ODK Central's own "Revoke access" ends the session and keeps the app user, which is then listed without a token: that is treated the same way (the row is stamped revoked and a new shared app user made). `RemoteAppUser::$token` is therefore nullable, an app user without a token is never adopted, and a `create()` answered without one is `central_unexpected_response`. `FakeOdkCentral::endAppUserSession()` stands for it. Recorded since on ODK Central v2026.3.1.
- **A shared row that is replaced loses its form rows**, like one revoked by `RevokeAppUser` (stamp, token cleared, rows deleted, one transaction).
- **Step 6 of 6.1 asks ODK Central only about forms not yet recorded as assigned.** `FormAccess::sync()` is called for each published form of the app user whose row has no `central_assigned_at`, not for every published form: a second `EnsureAppUser` sends two `GET`s (the project, the app users) however many forms the owner has. An assignment removed on ODK Central by hand is repaired by the next `sync()` of that form (C6's publish), not by `EnsureAppUser`.
- **A row with `central_id` and no token** (not reachable through the package, which writes both in one update) takes the token ODK Central lists for that id. `ReadAppUserCredential` refuses it until then.
- **The display name check covers every live row of the project.** A finished app user of either kind with the name is `display_name_taken`, and so is an unfinished shared one; only an unfinished enumerator with the name is resumed.
- **Revoking an unfinished row deletes every unrecorded app user with its name** on ODK Central, token or not: each is one the next provisioning could have adopted.
- **`FormAccess::sync()` refuses an inactive owner; `AppUserProvisioner::revoke()` does not.** The gate of `RevokeAppUser` refuses a change for an inactive owner as for every action; the provisioner itself must stay usable by `ArchiveOwner` (C9). A published form whose owner has no recorded project is a `LogicException`: that state cannot be reached through the package.
- **Unassignment covers every app user the project knows**, a revoked one included: `sync()` removes the assignment of any actor whose id a row of the project holds and that is not wanted. Only an actor no row holds is "unknown".
- **A row handed in is read again.** The actions load the `AppUser` and the forms from the database; a row that is gone, or a form that is not the owner's, is `OwnerMismatch`.
- **`Central\AppUserCredential`** is built from the server URL, the token, the project's id on ODK Central, the project's name and the display name. `projectName` and `displayName` are public; the token and the URL are private. `collectSettings()` also carries an empty `admin` object, as ODK Collect's settings document has one. `ReadAppUserCredential` throws the `central.url` or `central.credentials` precondition when ODK Central is not configured, because the address cannot be built.
- **`Exceptions\AppUserRefused`** has its reasons as constants and in `AppUserRefused::Reasons`, like `ProvisioningRefused`. The translations test is `Unit/Central/AccessTranslationsTest`.
- **Tests of section 9.3.** The endpoint cases for app users and assignments are in `EndpointsTest`, which also holds the method list of `AssignmentsEndpoint` (no role parameter, no project route). `ConcurrentProvisioningTest` has two cases for the shared app user: the second caller refused with `provisioning_busy` during the first's `POST` and then finding its row, and two callers converging with the lock lost. `FormAccessTest` runs against the fake only (`FakeOdkCentral::hasPublishedForm()`): the "form published by hand on a disposable Central" of 6.2 was not done. Shared arrangements are in `tests/Support/AccessHelpers.php`.
- **Fixtures (section 9.2).** New: `app-users-list.json` and `problem-403.1.json`, both written from the API reference when C5b was built; the token in them is sixty-four zeros. They were recorded afterwards, with the others ("As verified on ODK Central").
- **Restored skips (section 9.4).** The P1 case is `AppUserProvisionerTest` "creates the app user without giving it a role on the project"; the skipped original is removed from `OdkProjectServiceTest`, whose header names the replacement. No `restoreIn('C5'` remains.
- **Reference app.** `tests/Feature/Access/AppUsersTest.php` runs `EnsureAppUser`, `CreateEnumeratorAppUser` and `RevokeAppUser` on the four seeded profiles and one case of another team's manager, and adds who may read a credential. ODK Central is `tests/Support/FakedCentral.php`, the app's own small stand-in over `Http::fake` (the core's fake is not autoloaded in a host).
- **Real ODK Central (section 9.5)** was not run when C5b was built. It was written and run afterwards: the next list.

**As verified on ODK Central.** Run on 2026-12-22 against ODK Central v2026.3.1 (local, Docker) with `cd apps/reference && vendor/bin/pest --testsuite=Central`: 20 tests pass. Where this list and anything above differ, this list is what ODK Central does.

What passed, with no change to the package's `src/`:

- **The scaffold.** `CentralSandbox` and the smoke step worked as written on their first run.
- **Session recovery (runbook 20).** With the platform's session ended on ODK Central, a read and a write each send the request, get 401.2, sign in once and send it again. `DELETE /sessions/{token}` answers `{"success": true}`.
- **Projects (runbook 2).** `description` is accepted on `POST /projects` and returned by a read and by the list, so the marker works. `EnsureProject` twice sends one `POST`; with the local id cleared the same project is adopted from `GET /projects` by its marker; a project deleted on ODK Central answers 404.1 and gives `project_missing_on_central`, with nothing recreated. The platform's project is made once.
- **The workbook check.** The check form is created with `publish=false&ignoreWarnings=false`, is never published, and a second check replaces its draft (`POST …/draft` answers `{"success": true}`). 400.15 gives `Rejected` with pyxform's sentence from `details.error`. 400.16 gives `Passed` with one `central_warning` per entry of `details.warnings.xlsFormWarnings`. A form id that is taken answers 409.3.
- **App users and access (runbook 1).** With two forms published by the sandbox: an enumerator's token lists only its form on `formList`, downloads its definition (the other is 403.1) and submits to it (201); listing or making app users, reading submissions, listing forms over REST and deleting the project are 403.1. The shared token lists both forms. Neither app user appears in `GET /projects/{id}/assignments`. `SetAppUserForms` moves the access, and the same list again sends nothing. A repeated `assign()` is 409.3 and a repeated `unassign()` is 404.1, both read as done. After `RevokeAppUser` the token is refused at once (403, code 403.1 on a REST route) and the app user is no longer listed.
- **"Revoke access" by hand.** Ending an app user's session (`DELETE /sessions/{its token}`) leaves it listed with `token: null`, as the "As built in C5b" list assumed. `EnsureAppUser` then stamps the row revoked and makes a new shared app user that reaches both forms.

What differed, and what was changed:

- **`template-v1.xlsx` was refused (400.15).** Its list `district` has the choice `central` twice, once per region, which the package's own validation allows and pyxform refuses unless the settings sheet says `allow_choice_duplicates`. The two template fixtures now carry `allow_choice_duplicates: yes` (the generator, the fixtures README, `ParsedTemplateFixturesTest` and `FormResolverTest` follow). The package was not changed: a template that repeats a choice name per filter value and lacks the setting is rejected at import with ODK Central's sentence, which names the setting. C6 must carry the setting into every build; `FormResolver` already passes it through.
- **`template-v1.xlsx` then passes with a warning (400.16):** pyxform does not accept the regional language `French - Senegal (fr-SN)` as a machine-readable code. Every template with a regional language will carry this `central_warning`. Nothing was changed.
- **A 400.16 keeps nothing on ODK Central**, on the first upload included, so a template whose workbook always warns never gets a check form: each check is a `GET` and a `POST …/forms`. This is the behaviour section 4.1 wants; it was not known that it also means "no form".
- **The body of a project differs by route.** The answer to `POST /projects` carries `acteeId`; each project of `GET /projects` carries `verbs`; `GET /projects/{id}` carries neither. `archived` is `null`, not `false`, until a project is archived (`RemoteProject` already read it so). The fake now answers each shape, and `project.json`, `project-read.json` (new) and `projects-list.json` are recorded.
- **A new app user is answered with `csrf` and `expiresAt`** as well as its token; the list has the token only. The fake and `app-user.json` follow.
- **409.3 carries `details.table`**, and a repeated assignment names the fields `actorId`, `roleId`, `acteeId`. The fake follows (the tables it names for an entity list, a property and an entity are not recorded).
- **400.15 has `details.error` and `details.warnings: null`**, and no `result` key. **400.16 has only the kinds of warning that occurred**: `workflowWarnings` was absent. Both fixtures are the recorded bodies; `CentralWorkbookChecker` read both correctly.
- **A form that has only a draft describes itself as that draft**: `GET …/forms/{id}` answers the draft's `version` and `draftToken`, not nulls. A draft has no `enketoOnceId`. The fake follows. `RemoteForm` needed nothing.
- **A submission to a form the app user was not given is 401 on the OpenRosa route** (`POST …/submission`), not 403, and nothing is stored. An OpenRosa refusal is an XML body, so a code can only be read from a REST route.
- **A published form has an assignment ODK Central made itself**, to an actor that is not an app user and under another role. `GET …/assignments/app-user` does not list it, so `FormAccess` never sees it. The fake does not make it.

Fixtures recorded (section 9.2): `session`, `success`, `project`, `project-read`, `projects-list`, `app-user`, `app-users-list`, `form-assignments`, `form-assignments-by-role`, `form-draft`, `problem-400.15`, `problem-400.16`, `problem-403.1`, `problem-409.3`, and the messages of `problem-401.2` and `problem-404.1`. Still documented only: `form.json`, the form attachment, field, entity and OData entity bodies, `problem-409.6`'s message, and `workflowWarnings`.

What still cannot be shown on a real ODK Central, and is proved against the fake only: a connection failure, a timeout, 408, 429 and 5xx, with the bounded retries of a `GET`; a write whose answer was lost and the one read that follows it; two first callers at once (two MySQL connections); a 404 without ODK Central's code. Not tried: an account that is not an administrator, an archived project, `ODK_PLATFORM_PROJECT_ID`, and form access on a form the package published (C6, L91).

Implementation design for [C5 of the Part C plan](2026-12-01-part-c-redesign.md#c5-central-client-and-provisioning). It turns "Transport and provisioning" in [section 6 of the target design](2026-11-27-target-design.md#6-central-builds-and-publishing) into classes, signatures, rules and tests, on what [C2](2026-12-21-part-c-c2-implementation.md), [C3](2026-12-21-part-c-c3-implementation.md) and [C4](2026-12-22-part-c-c4-implementation.md) built. Acceptance is in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) (L87, L88). The findings it closes are P6, P20 and P22 of the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md), the transport half of P21, and the local half of P1 (no role on the project; form-level access is finally proved with a real publish in C6, L91).

Out of scope: building, deploying and publishing a form, draft tokens and the draft QR code, calling the access step from a publish (C6), entity lists (C8), pulls, scheduled work, closing forms and archiving a project (C9), any Filament UI and the rendering of a QR image (step 7b).

**No migration is needed.** [Section 10](#10-schema-fit) lists where a rule is carried by convention.

Conventions:

- ODK Central's terms: project, app user, form draft, assignment, role. "Shared app user" is the one live app user of a project with `scope = owner`. "Enumerator app user" has `scope = enumerator`. "Platform project" is the `odk_projects` row with no owner (A5). "Check form" is the draft-only form in the platform project that a template's workbook is checked on; its xmlFormId is `odk_templates.central_form_id`.
- "Write" means any request that is not a `GET`.
- Namespaces are under `Stats4sd\OdkLink\Core`. New code goes in `Central\` (approved in C3), `Actions\`, `Exceptions\` and `Support\`. No new base folder.
- Nothing is kept for legacy compatibility: `Services\OdkLinkService`, `Services\OdkLinkServices\OdkProjectService`, `Exceptions\OdkCentralRequestException`, `Central\UnavailableWorkbookChecker`, the cache key `odk-token` and the issue code `central_check_skipped` are deleted.

## 1. Delivery

Two stacked PRs. They are clearly separable: the first changes how an import behaves and replaces the transport; the second adds credentials and uses nothing the first does not already ship. Each keeps the three suites green on MySQL, PHPStan clean with empty baselines and Pint clean.

| PR | Branch | Stacked on | Contents |
| --- | --- | --- | --- |
| C5a | `part-c/c5a-central-client` | `part-c/c4b-modules-and-mappings` | `Central\CentralConnection`, `CentralSessions`, `CentralClient`, `CentralFailure`, `Exceptions\CentralRequestFailed`, the endpoints `ProjectsEndpoint` and `FormsEndpoint` with `RemoteProject` and `RemoteForm`, `Support\ProvisioningLock`, `Central\ProjectIdentity`, `Central\ProjectProvisioner`, `Actions\EnsureProject`, `Exceptions\ProvisioningRefused`, `Central\CheckCopy`, `Central\CentralWorkbookChecker` bound in the provider, the `ImportTemplateJob` change, `OperationFailure::fromThrowable()` for Central failures, config and host checks, removal of the old service, the `FakeOdkCentral` additions, recorded fixtures, the real-Central steps for sessions, projects and the workbook check |
| C5b | `part-c/c5b-app-users` | `part-c/c5a-central-client` | `AppUsersEndpoint`, `AssignmentsEndpoint`, `RemoteAppUser`, `Central\AppUserProvisioner`, `Central\FormAccess` with `FormAccessResult`, `Central\AppUserCredential`, the actions `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser` and `ReadAppUserCredential`, `Exceptions\AppUserRefused`, the real-Central access and revocation steps, restored skips, ledger, roadmap, change log |

The checker needs the platform project, so project provisioning lands with the transport in C5a. If review asks for one PR, the two merge without rework into `part-c/c5-central`.

## 2. Abilities

No new ability and no new `OperationType` or `LockKind`. Provisioning is synchronous and bounded: it runs inside the request that asks for it or inside another feature's operation (the deploy of C6), never as an operation of its own (C2 design 5.2).

| Ability | Access | Subject and owner | Actions |
| --- | --- | --- | --- |
| `templates.manage` | Change | No subject, platform scope | `EnsureProject` for the platform project |
| `forms.deploy` | Change | No subject, the owner named | `EnsureProject` for an owner |
| `appUsers.manage` | Change | No subject, the owner named | `EnsureAppUser`, `CreateEnumeratorAppUser` |
| `appUsers.manage` | Change | The `AppUser` (its owner is its project's) | `SetAppUserForms`, `RevokeAppUser` |
| `appUsers.manage` | View | The `AppUser` | `ReadAppUserCredential` |

- `Central\ProjectProvisioner`, `AppUserProvisioner` and `FormAccess` authorise nothing, like `FormCreator`: the actions above, the workbook checker (inside an import already authorised by `templates.manage`) and the jobs of C6 call them. Each refuses an inactive owner itself (`OwnerInactive`), so no caller can skip that.
- An admin who may only view a team's access (D27–28) holds `appUsers.manage` View for that owner and can read a credential but change nothing.
- Every guarded action has one `expectGuarded()` test.

## 3. Transport (L88, P6, P20)

One request path. Nothing outside `Central\CentralClient` and `Central\CentralSessions` calls the `Http` facade (`tests/Architecture/CentralTransportTest.php` greps `src/`).

### 3.1 Classes

```php
namespace Stats4sd\OdkLink\Core\Central;

final readonly class CentralConnection
{
    public function __construct(public string $url, public string $username, #[\SensitiveParameter] public string $password) {}

    /** Null when ODK_URL, ODK_USERNAME or ODK_PASSWORD is blank. Trims a trailing slash and a trailing /v1. */
    public static function fromConfig(): ?self;

    /** Throws MissingPrecondition with HostEnvironment::centralUrlMissing() or centralCredentialsMissing(). No request is made. */
    public static function required(): self;

    public function baseUrl(): string;   // {url}/v1
    public function key(): string;       // sha256 of "{lower-cased url}|{lower-cased username}"
}

class CentralSessions
{
    public function token(CentralConnection $connection): string;
    /** Called after a 401. Signs in unless another process has already replaced $refused in the cache. */
    public function renew(CentralConnection $connection, #[\SensitiveParameter] string $refused): string;
    public function forget(CentralConnection $connection): void;
}

class CentralClient
{
    public function __construct(private CentralConnection $connection, private CentralSessions $sessions, private Redactor $redactor) {}

    /** @return array<mixed> */
    public function get(string $path, array $query = []): array;
    /** @return array<mixed> */
    public function post(string $path, array $json = [], array $query = []): array;
    /** @return array<mixed> */
    public function patch(string $path, array $json): array;
    public function delete(string $path): void;
    /** Sends the bytes of a local file as the body. @return array<mixed> */
    public function upload(string $path, string $filePath, string $contentType, array $query = [], array $headers = []): array;
}
```

- The provider binds `CentralConnection` to `CentralConnection::required()` and `CentralClient` to a plain `bind` (no singleton: a test or a later release may use another connection). `CentralSessions` is a singleton with no state of its own.
- The typed endpoints wrap the client and hold every URL. C5 ships only what it calls; C6, C8 and C9 add methods to the same classes.

| Endpoint class | Methods in C5 | Central route |
| --- | --- | --- |
| `ProjectsEndpoint` | `list(): list<RemoteProject>`, `find(int $id): ?RemoteProject`, `create(string $name, string $description): RemoteProject` | `GET /projects`, `GET /projects/{id}`, `POST /projects` |
| `FormsEndpoint` | `find(int $project, string $xmlFormId): ?RemoteForm`, `draft(int $project, string $xmlFormId): ?RemoteForm`, `create(int $project, string $path, bool $ignoreWarnings = false): RemoteForm`, `replaceDraft(int $project, string $xmlFormId, string $path, bool $ignoreWarnings = false): RemoteForm`, `delete(int $project, string $xmlFormId): void` | `GET …/forms/{id}`, `GET …/forms/{id}/draft`, `POST …/forms?publish=false&ignoreWarnings=`, `POST …/forms/{id}/draft?ignoreWarnings=`, `DELETE …/forms/{id}` |
| `AppUsersEndpoint` (C5b) | `list(int $project): list<RemoteAppUser>`, `create(int $project, string $displayName): RemoteAppUser`, `revoke(int $project, int $actorId): void` | `GET`, `POST …/app-users`, `DELETE …/app-users/{id}` |
| `AssignmentsEndpoint` (C5b) | `appUsersOf(int $project, string $xmlFormId): list<int>`, `assign(int $project, string $xmlFormId, int $actorId): void`, `unassign(int $project, string $xmlFormId, int $actorId): void` | `GET`, `POST`, `DELETE …/forms/{id}/assignments/app-user[/{actorId}]` |

- A `find()` returns `null` for 404.1. `delete()`, `revoke()` and `unassign()` treat 404 as done; `assign()` treats 409.3 as done. These are the only status codes an endpoint swallows.
- The role is always the system name `app-user` (recorded: role ids differ per install). No endpoint takes a role parameter, so nothing can assign `manager` (P1).
- `RemoteProject` (`id`, `name`, `description`, `archived`), `RemoteForm` (`xmlFormId`, `version`, `state`, `draftToken`, `publishedAt`) and `RemoteAppUser` (`id`, `displayName`, `token`) are `final readonly`, built by `fromResponse(array)`, which throws `central_unexpected_response` for a missing key. `RemoteAppUser::$token` is `#[\SensitiveParameter]` and the class has no `toArray()`.

### 3.2 Rules of the one request path

| Rule | Behaviour |
| --- | --- |
| Timeouts | Every request sets a connect timeout and a total timeout. Defaults: connect 5 s, JSON request 30 s, `upload()` 120 s. Config `odk.http.connect_timeout`, `odk.http.timeout`, `odk.http.upload_timeout`, each read with its default (the host's published `odk` block replaces the package's). `HostConfiguration` gains the error `central.http_timeouts`: each is a positive integer, and `upload_timeout` and `get_attempts × timeout` are each below half of `operations.running_timeout` (C2 design 5.3) |
| Credentials | The session token is cached under `odk-link:central:session:{CentralConnection::key()}`, encrypted with `Crypt::encryptString()`, until Central's `expiresAt` less five minutes (12 hours when the answer has no readable `expiresAt`). Another endpoint or another account never reads this token (P6). The key `odk-token` is gone |
| Signing in | `POST /sessions`. It is the one write the client may repeat, under the `GET` rule below: a second session changes nothing on Central and expires by itself. A 401 on sign-in is `central_authentication_failed` at once. Two processes that sign in together each get a valid token; the last one cached wins. No lock |
| One re-authentication | A 401 on an authenticated request (Central answers 401.2 for a dropped session, a missing token and a bad token alike) calls `CentralSessions::renew()` and sends the same request once more, whatever its method: a 401 proves Central did nothing. A second 401 is `central_authentication_failed`. `renew()` compares the refused token with the cached one, so ten workers that hit a dropped session open one or two sessions, not ten |
| Retries | `GET` only: at most `odk.http.get_attempts` (default 3) attempts, waiting 250 ms then 1 s (`Illuminate\Support\Sleep`, so tests fake it), on a connection failure, a timeout, 408, 502, 503 and 504, and on 429 when `Retry-After` is five seconds or less. No use of `Http::retry()` or `->throw()` |
| Writes | Sent once. A write that got a 4xx other than 408 did not happen and fails with its code. A write with no answer, a 408 or a 5xx is **outcome unknown**: the exception says so (`outcomeUnknown = true`) and the client does nothing more. The caller reconciles by reading ([section 3.4](#34-how-a-write-whose-answer-was-lost-is-reconciled)) |
| Errors | Central's JSON problem is read as `status`, `code` (kept as Central's own text, for example `409.3`) and `message`. A body that is not JSON (the HTML page of a proxy) gives no code and no message. Local exceptions never reuse these fields |
| Redaction | The exception message is built from the method, the path and the failure code only: never a request body, a header or a query string. The path and Central's message pass through `Redactor::withSecrets($sessionToken)`, which already removes `Bearer …`, `/key/{token}`, the platform username and password. The password is never put in a log context. An app-user token in scope is added with `withSecrets()` by the class that holds it |
| Logging | One `Log::warning('ODK Central request failed', …)` per failed call, after its retries: method, redacted path, status, Central code, failure code, attempts. One `Log::info` per sign-in with the host name only. Nothing is logged for a success |
| Not configured | `CentralConnection::required()` throws `MissingPrecondition` before any request. Scheduled work (C9) asks `CentralConnection::fromConfig()` first, logs once and exits; C5 ships and tests the guard |

### 3.3 The typed exception and failure codes

```php
namespace Stats4sd\OdkLink\Core\Exceptions;

final class CentralRequestFailed extends RuntimeException
{
    public function __construct(
        public readonly CentralFailure $failure,
        public readonly string $method,
        public readonly string $path,            // redacted, no query string
        public readonly ?int $status = null,
        public readonly ?string $centralCode = null,
        public readonly ?string $centralMessage = null,   // redacted
        public readonly bool $outcomeUnknown = false,
        ?Throwable $previous = null,
    ) {}

    public function userMessage(): string;               // OperationFailure::messageFor($this->failure->value)
    public function toOperationFailure(): OperationFailure;   // code, central: {status, code, message}, global from the enum
}
```

`Central\CentralFailure` is a string-backed enum. Its value is the operation failure code; the sentence is `odk-link::operations.failures.{code}` in `resources/lang/en/operations.php`.

| Case | Code and translation key suffix | When | `global` |
| --- | --- | --- | --- |
| `NotConfigured` | `central_not_configured` | Used by `OperationFailure::fromThrowable()` for a `MissingPrecondition` whose code is `central.url` or `central.credentials` | Yes |
| `Unreachable` | `central_unreachable` | No answer: connection refused, DNS, TLS, timeout | Yes |
| `Unavailable` | `central_unavailable` | 408, 429, 5xx | Yes |
| `AuthenticationFailed` | `central_authentication_failed` | 401 on sign-in, or a second 401 after signing in again | Yes |
| `Forbidden` | `central_forbidden` | 403: the platform account lacks the right | Yes |
| `NotFound` | `central_not_found` | 404 that the endpoint does not treat as an answer | No |
| `Conflict` | `central_conflict` | 409 that the endpoint does not treat as an answer | No |
| `Rejected` | `central_rejected` | Any other 4xx | No |
| `UnexpectedResponse` | `central_unexpected_response` | A 2xx whose body is not JSON or lacks a key the client reads | Yes |

- `OperationFailure::fromThrowable()` gains two arms: `CentralRequestFailed` → `toOperationFailure()`, and `ProvisioningRefused` → its reason as the code. A job that lets either escape therefore fails with the right code and one notification per cause (`global` groups an outage across subjects).
- Two further operation failure codes come from provisioning ([section 5](#5-projects-l87-p22)): `project_missing_on_central` and `project_archived`, both not global.
- Sentences (final wording at implementation): `central_not_configured` "ODK Central is not set up for this platform, so the work was not carried out."; `central_unreachable` "ODK Central could not be reached. Nothing was changed there by this step. Try again later."; `central_unavailable` "ODK Central is not responding normally. Try again later."; `central_authentication_failed` "ODK Central refused the platform's sign-in. An administrator needs to check the account."; `central_forbidden` "The platform's account on ODK Central is not allowed to do this."; `central_not_found`, `central_conflict`, `central_rejected` "ODK Central did not accept the request. The details have been recorded for an administrator."; `central_unexpected_response` "ODK Central answered in a way the platform does not understand."; `project_missing_on_central` "The project for this owner no longer exists on ODK Central. An administrator needs to resolve this before anything else is sent."; `project_archived` "The project for this owner is archived on ODK Central."

### 3.4 How a write whose answer was lost is reconciled

No class repeats a write because it failed. Every class that writes to Central is an "ensure": it reads Central first and writes only what is missing, so running it again after any failure is the reconciliation. On top of that, a create that comes back `outcomeUnknown` is followed by **one** read in the same call; if the read shows the object, it is adopted, otherwise the exception is rethrown. A second `POST` is never sent in the same call.

| Write | Idempotency key | How it is found again |
| --- | --- | --- |
| Create project | `odk_projects.owner_key` (unique) and the project marker | `GET /projects`, the project whose `description` contains the marker |
| Create app user | Shared: `odk_app_users.shared_key` (unique). Enumerator: `(project_id, display_name)` among live rows | `GET …/app-users`, an app user with the row's `display_name` whose id no local row holds |
| Assign | `(app_user_id, form_id)` (unique) and Central's own `(actor, role, form)` | `GET …/assignments/app-user`; a repeated `POST` is answered 409.3 |
| Unassign, revoke, delete form | The object's id | A repeated `DELETE` is answered 404 |
| Upload to the check form | `odk_templates.central_form_id` | `GET …/forms/{id}`: present means replace the draft, absent means create |

## 4. The workbook check

### 4.1 `Central\CentralWorkbookChecker`

`final class CentralWorkbookChecker implements WorkbookChecker`, bound as the singleton for `WorkbookChecker` in `OdkLinkCoreServiceProvider`. `check(Template $template, string $workbookPath): WorkbookCheckResult` never throws for Central or transport and is never called inside a transaction (the contract of C3).

1. `CentralConnection::fromConfig()` is null: return `NotConfigured`. No request.
2. `ProjectProvisioner::ensure(null)` gives the platform project. A `CentralRequestFailed`, `ProvisioningRefused` or `MissingPrecondition` here returns `Unavailable` with `central` filled.
3. `CheckCopy::make($workbookPath, $template->central_form_id): string` writes a temporary copy whose `settings` sheet has `form_id` set to the template's `central_form_id` and `version` set to `check` (the sheet is added when the workbook has none). It loads with PhpSpreadsheet's `Xlsx` reader and saves with its `Xlsx` writer; `survey` and `choices` are not touched. The stored revision is never altered. The copy is removed in a `finally`.
4. `FormsEndpoint::find($projectId, $formId)`. Absent: `create(…, ignoreWarnings: false)`. Present: `replaceDraft(…, ignoreWarnings: false)`. The check form is never published, so it never has a version, a submission or an assignment.
5. Map the answer:

| Central | Result |
| --- | --- |
| 200 | `Passed`, no issue |
| 400.16 | `Passed` with one `central_warning` per warning in `details.warnings` (`xlsFormWarnings` and `workflowWarnings`). No second request with `ignoreWarnings=true`: the answer is the verdict, and nothing needs to exist on Central afterwards |
| 400.15 | `Rejected` with one `central_error` holding Central's message, `central` filled |
| 409.3 on `create` | The form appeared between the read and the write: `replaceDraft()` once |
| Anything else, including outcome unknown | `Unavailable` with `central` = `{status, code, message}` |

Central's text passes through `Redactor` before it becomes an issue parameter. The upload is never retried: a lost answer is `Unavailable`, and the user's next import reads the form and replaces its draft.

### 4.2 `ImportTemplateJob`

"Central did not answer" becomes a failure. Between the `checking_with_central` checkpoint and `applying`:

```php
$check = app(WorkbookChecker::class)->check($template, $path);

if (! $check->status->answered()) {
    $operations->fail($handle, new OperationFailure(
        self::CentralCheckUnavailable,
        params: ['reason' => $check->status->value],   // not_configured | unavailable
        central: $check->central,
        global: true,
    ));

    return;
}

$issues->merge($check->issues);
```

- `issuesOfCheck()` and `IssueCode::CentralCheckSkipped` are removed, with the sentence in `import.php`, the row in section 3.2 of the C3 design and in the README.
- `TemplateImportCompleted::$centralChecked`, `context.report.central_checked` and the sentence `import_completed_unchecked` are removed: an applied import was always checked, and an identical upload repeats a workbook that was.
- The failure is `global`, so an outage during ten imports notifies administrators once (`cause_key` `global:central_check_unavailable`). The template, its current revision and every owner's content are untouched, as for any failed import.
- The translation `central_check_unavailable` already exists. `ImportTemplateJobTest`'s dataset gains the two reasons.
- Consequence for hosts and suites: with no ODK Central configured, no template can be imported. The package `TestCase` calls `Http::preventStrayRequests()`, `prepareImports()` installs the scripted `FakeCentralWorkbookChecker` (passing) and the reference app's import tests bind a passing checker of their own (`tests/Support/PassingWorkbookChecker.php`), plus one test that an import with `ODK_URL` unset fails with `central_check_unavailable` (runbook step 27, client half).

## 5. Projects (L87, P22)

### 5.1 `Support\ProvisioningLock`

`hold(int $ownerKey, Closure $work): mixed` serialises provisioning per owner (the platform is key 0). It is a MySQL named lock, `GET_LOCK('odk-link:' . sha1("{database}|provision|{ownerKey}"), $wait)`, released in a `finally` with `RELEASE_LOCK`.

- It is not a transaction and holds no row: HTTP is allowed while it is held, which a row lock would forbid (design 3: "never hold a database transaction open across HTTP").
- MySQL frees it when the connection ends, so a killed worker cannot leave it behind (the objection to cache locks in C2 design 5.2).
- It is re-entrant on one connection, so `AppUserProvisioner` holds it around `ProjectProvisioner`.
- Waiting longer than `odk.http.timeout + 5` seconds throws `ProvisioningRefused` with `provisioning_busy`.
- It is an optimisation of the common case, not the guarantee. The guarantee is the unique keys `odk_projects (owner_key)`, `odk_projects (central_project_id)` and `odk_app_users (shared_key)` plus the guarded updates below, which hold even if the lock is lost.

### 5.2 `Central\ProjectIdentity`

- `name(?Model $owner): string` is `"{prefix} - {ownerName()}"`, or `"{prefix} - template checks"` for the platform project, cut to 255 characters. `prefix` is `odk.project_prefix`, defaulting to `app.name`. The old 57-character rule is dropped.
- `marker(int $ownerKey): string` is `'odk-link:' . substr(hash_hmac('sha256', "project|{$ownerKey}", config('app.key')), 0, 20)`. It is sent as the last line of the project's `description`. It lets a project that exists on Central but not locally be recognised, and because it is keyed by the application key, a staging install that shares the Central account cannot adopt production's project for the same owner id.

### 5.3 `Central\ProjectProvisioner::ensure(?Model $owner): Project`

No authorisation. `Actions\EnsureProject::handle(Actor $by, ?Model $owner = null): Project` is the guarded entry ([section 2](#2-abilities)).

1. `CentralConnection::required()`. An owner that is not active: `OwnerInactive`. A local row with `archived_at`: `ProvisioningRefused` `project_archived`.
2. **Provisioned row** (`central_project_id` set): `ProjectsEndpoint::find()`. Present and not archived: return the row. Absent: `project_missing_on_central`. Archived there: `project_archived`. A missing project is never recreated by itself: it held forms and submissions, and silently replacing it would hide their loss.
3. **Otherwise**, inside `ProvisioningLock::hold($ownerKey, …)`:
    1. `insertOrIgnore` the row (`owner_id`, `name`), then read it again. A racing caller that already finished: return its row.
    2. Platform row with `odk.platform_project_id` set: `find()` it. Present: adopt it with Central's name. Absent: `MissingPrecondition` with the new `HostEnvironment::platformProjectMissing()` (code `central.platform_project`, error). The same check runs in `odk-link:check`.
    3. Else `ProjectsEndpoint::list()` and look for the marker. Found: adopt the lowest id and log the others' ids as a warning. Nothing is deleted on Central.
    4. Else `create($name, $description)`. On `outcomeUnknown`, step 3 once more, then rethrow if still absent.
    5. Adopt: `UPDATE odk_projects SET central_project_id = ?, name = ? WHERE id = ? AND central_project_id IS NULL`. Zero rows: another caller won; read the row again and return it, logging the Central id this call created as an orphan. A duplicate key on `central_project_id` (the configured platform project already belongs to an owner) is the `central.platform_project` precondition.

- Each local write is its own statement. No transaction is open during a request.
- **Crash between the Central call and the local write**: the row stays with no `central_project_id`. The next caller reaches step 3.3 and adopts the project by its marker. Nothing else can have used the project, because nothing had its id.
- **Two first callers**: the second waits on the lock and returns at 3.1. Without the lock (two connections that lost it) both may create; the guarded update lets one win, and the other's empty project stays on Central carrying the marker and is logged.
- **Creating an owner never calls Central** (L87): there is no model hook in the package and none is asked of the host. A project appears on the first `EnsureProject`, `EnsureAppUser`, `CreateEnumeratorAppUser`, import check or deploy.
- The project is not renamed when the owner's name changes, and not archived here: archiving is `ArchiveOwner` (C9).

## 6. App users and access (C5b)

### 6.1 `Central\AppUserProvisioner`

No authorisation. Everything runs inside `ProvisioningLock::hold($project->owner_key, …)` after `ProjectProvisioner::ensure($owner)`.

`shared(Model $owner): AppUser`:

1. The live shared row of the project (`scope = owner`, `revoked_at IS NULL`). None: insert it with `display_name` from `odk.shared_app_user_name` (default `Shared access`); the unique `shared_key` makes two inserts converge, and the loser reads the winner's row.
2. `AppUsersEndpoint::list()`.
3. Row finished (`central_id` and `token` set) and Central lists that id: keep it. Central no longer lists it (revoked there by hand): stamp `revoked_at`, clear `token`, and start again at 1.
4. Row unfinished: adopt the listed app user with the row's `display_name` whose id no local row of the project holds (the highest id when there are several, the others logged). None: `create()`. On `outcomeUnknown`, list once more, then rethrow.
5. Store with `UPDATE … SET central_id = ?, token = ? WHERE id = ? AND central_id IS NULL` (the token through the `encrypted` cast, `forceFill`).
6. Insert the missing `odk_app_user_forms` rows: one per form of the owner. Then `FormAccess::sync()` for each of those forms that is published.

`enumerator(Model $owner, string $displayName, array $forms): AppUser`: the same steps 2 to 5 for a row with `scope = enumerator`. A live **finished** row with that name in the project is refused (`display_name_taken`); a live **unfinished** one is resumed, which makes a retry after a crash safe. The rows of step 6 are the given forms only.

- No project-level assignment is ever made. An app user with no form assignment can list, download and submit nothing.
- **Crash between `create()` and the local write**: the row stays unfinished and the next call adopts the app user by name in step 4. Display names are unique among the live app users of a project for this reason.

### 6.2 `Central\FormAccess::sync(Form $form): FormAccessResult`

The one place an assignment is made or removed. No authorisation. Never inside a transaction.

1. The form is not published (`published_build_id` is null): return `FormAccessResult::notPublished()`. No request. The design assigns "on published forms only".
2. Insert the missing row for the project's live shared app user, so a form created after the credential still reaches it.
3. Wanted: the `central_id` of every live, finished app user with a row for this form. Actual: `AssignmentsEndpoint::appUsersOf()`.
4. `assign()` each wanted actor that is missing, then stamp `central_assigned_at` with a guarded update. `unassign()` each actual actor that is an app user of this project known locally and not wanted. An actor the platform does not know is left alone and logged.
5. Return `assigned`, `unassigned`, `unknown` (ids).

A crash between an assignment and its stamp leaves `central_assigned_at` empty; the next `sync()` reads Central, finds the assignment and stamps it.

**Now and later.** No form exists on Central before C6, so in C5 every real form answers `notPublished()`: the local rows are the recorded intent. C5 proves `sync()` against the fake (a form with a published build and `FakeOdkCentral::hasPublishedForm()`) and against a form published by hand on a disposable Central. C6's publish calls `FormAccess::sync($form)` as its access step, under the form build lock, and resumes it from `central_assigned_at IS NULL` (L91, final proof there).

### 6.3 Actions

| Action | Signature | Rules |
| --- | --- | --- |
| `EnsureAppUser` | `handle(Actor $by, Model&FormOwner $owner): AppUser` | Returns the live shared app user, creating or repairing it. The design's `scope` argument is dropped: only the shared credential can be "ensured"; an enumerator is created |
| `CreateEnumeratorAppUser` | `handle(Actor $by, Model&FormOwner $owner, string $displayName, array $forms = []): AppUser` | `$forms` is `list<Form>`, each the owner's (`OwnerMismatch` otherwise). Display name: trimmed, 1 to 255 characters (`display_name_invalid`), free among the project's live app users (`display_name_taken`) |
| `SetAppUserForms` | `handle(Actor $by, AppUser $appUser, array $forms): AppUser` | Enumerator only (`shared_has_every_form`), not revoked (`revoked`), each form the owner's. For a removed form that is published: `unassign()` on Central first, then delete the row. For an added form: insert the row, then `FormAccess::sync()`. The same list again makes no request and writes nothing |
| `RevokeAppUser` | `handle(Actor $by, AppUser $appUser): AppUser` | Central first: `AppUsersEndpoint::revoke()` (404 is done). Then one transaction: stamp `revoked_at`, clear `token`, delete its `odk_app_user_forms` rows. Already revoked: nothing sent or written. An unfinished row is looked up by name first and revoked if Central has it. Central first because the other order could show "revoked" while the token still works; a crash in between leaves a live local row whose token Central already refuses (403, recorded), and the same call again finishes it |
| `ReadAppUserCredential` | `handle(Actor $by, AppUser $appUser): AppUserCredential` | The only way a token leaves the model. Refused for a revoked or unfinished app user (`AppUserRefused` `not_available`) |

`Central\AppUserCredential` (`final readonly`): `serverUrl()` is `{url}/v1/key/{token}/projects/{central_project_id}`, `collectSettings(): array` is the settings document ODK Collect reads (`general.server_url`, `project.name`), `qrPayload(): string` is its zlib-compressed, base64 text. The class is not `JsonSerializable` and has no `__toString()`. Rendering an image is the UI's. `tests/Architecture/AppUserTokenTest.php`: `->token` is read only in `Central\` and `ReadAppUserCredential`.

`Exceptions\AppUserRefused` (`reason()`, sentence from the new `odk-link::access.refusals.{reason}` in `resources/lang/en/access.php`) carries what a user can cause: `display_name_invalid`, `display_name_taken`, `shared_has_every_form`, `revoked`, `not_available`. `Exceptions\ProvisioningRefused` carries `project_missing_on_central`, `project_archived` and `provisioning_busy`, with sentences under `operations.failures` because a job can fail with them. A translations test holds reasons and sentences together, as `IssueTranslationsTest` does.

## 7. Concurrency and resumability, in one place

| Event | State left | What the next call does |
| --- | --- | --- |
| Two first requests for one owner's project | One row (`owner_key`), one waits on the lock | The second returns the first's row |
| Crash after `POST /projects`, before the local write | Row without `central_project_id`; a project with the marker on Central | Adopts by marker |
| Answer to `POST /projects` lost | The same | One read in the same call; else the next call adopts |
| Two first requests for the shared app user | One live row (`shared_key`) | The second returns the first's row |
| Crash after `POST …/app-users` | Unfinished row; an unclaimed app user on Central | Adopts by display name, reads its token from the list |
| Crash after `POST …/assignments` | Row with no `central_assigned_at` | `sync()` reads, finds it, stamps |
| Crash after `DELETE …/app-users/{id}` | Live local row, token refused by Central | `RevokeAppUser` again: 404, then the local stamp. `EnsureAppUser` also notices and replaces it |
| Session dropped by Central | Cached token refused | One sign-in, the request repeated once |
| Central down during an import | Operation failed `central_check_unavailable`, template untouched | A new import |
| Project deleted on Central by hand | Provisioned row, 404 | `project_missing_on_central` until an administrator decides |

Nothing in C5 holds a transaction across a request, and no step depends on a previous call having finished.

## 8. Config, host checks and housekeeping

```php
'odk' => [
    'url' => env('ODK_URL'),
    'username' => env('ODK_USERNAME'),
    'password' => env('ODK_PASSWORD'),
    'platform_project_id' => env('ODK_PLATFORM_PROJECT_ID'),
    // Starts the name of every project this platform creates on ODK Central. Null uses the application name.
    'project_prefix' => env('ODK_PROJECT_PREFIX'),
    // The display name of an owner's shared app user. It is the submitter name on submissions sent with it.
    'shared_app_user_name' => 'Shared access',
    'http' => ['connect_timeout' => 5, 'timeout' => 30, 'upload_timeout' => 120, 'get_attempts' => 3],
],
```

- `HostConfiguration`: `central.http_timeouts` (error). `HostEnvironment`: `central.platform_project` (error, one `GET` when `ODK_PLATFORM_PROJECT_ID` and the connection are set) and `central.sign_in` (warning, one sign-in with the configured account), both only in `odk-link:check`. Rows in section 4.3 of the C2 design and in `HostConfigurationTest`.
- Provider: bind `CentralConnection`, `CentralClient`, `WorkbookChecker` → `CentralWorkbookChecker`; remove the `OdkLinkService` singleton. `tests/Architecture/RemovedClassesTest.php` gains the deleted classes. `tests/Smoke/PackageBootTest.php` resolves `WorkbookChecker` in place of the old service.
- Reference app: the published `config/odk-link.php` copy gains the new keys; README documents `ODK_PROJECT_PREFIX`, that imports need a reachable ODK Central, and the Central suite's new steps.
- Docs: core `CLAUDE.md` (State, a "Central (C5)" section, the "What is left" list), core `README.md`, `UPGRADING.md` (removed classes, the removed event property and issue code, the new config keys, "imports now need ODK Central"), `tests/fixtures/README.md`, `apps/reference/tests/Central/README.md` (rows 1, 2, 20, 21, 27), the ledger rows, the Part C plan status, `RESTRUCTURING.md`, and a change log `docs/change-logs/…-part-c-c5-central.md` linked from this file.

## 9. Test plan

### 9.1 `FakeOdkCentral` additions

- `loseAnswerOf(string $method, string $route, int $times = 1)`: handles the request, then answers with a failed connection. `failNext()` and `timeOutNext()` leave the fake's state untouched, so today nothing can stand for "Central did it and the answer was lost".
- `failNext()` gains `?array $details`, for the 400.15 and 400.16 bodies of a conversion (the fake does not convert workbooks).
- `GET /projects/{id}/forms/{xmlFormId}/assignments/{role}`, answering the actors that hold the role.
- `duringNext(string $method, string $route, Closure $callback)`: runs a callback while a request is "in flight", for the race tests.

### 9.2 Fixtures to record

Recorded on the local ODK Central (done on 2026-12-22, after C5b: see "As verified on ODK Central"), with synthetic values, and the README table moved from "Documented" to "Recorded": `session.json`, `project.json` (with `description`), `success.json`, `app-user.json`, `form-assignments.json`, `form-draft.json`. New: `projects-list.json`, `app-users-list.json` (it carries tokens: confirm), `form-assignments-by-role.json`, `problem-400.15.json`, `problem-400.16.json`, `problem-403.1.json` (a revoked key), `problem-409.3.json` (a repeated assignment and an existing form). `FakeOdkCentralShapeTest` gains a case per new file.

### 9.3 Package tests against the fake

| File (`tests/Unit/…`) | Cases |
| --- | --- |
| `Central/CentralConnectionTest` | Blank URL, username or password gives null; `required()` throws the matching precondition and sends nothing; a trailing slash and `/v1` are trimmed; the key differs by endpoint and by account |
| `Central/CentralSessionsTest` | One sign-in for many requests; a token cached for one endpoint and account is not used for another (P6); the cached value is not the plain token; the lifetime follows `expiresAt`; `renew()` signs in once when two callers report the same refused token. Replaces `Unit/Services/OdkLinkServiceTest`, whose three cases assert the single `odk-token` key |
| `Central/CentralClientTest` | `it('signs in again once on a 401.2 and repeats the request')` (`sessionsOpened()` is 2); a second 401 is `central_authentication_failed`; `it('retries a GET at most three times with backoff')` for a timeout, 502, 503, 504 and a short 429; `it('never repeats a write')` for the same failures (one request received); a write with no answer or a 5xx is `outcomeUnknown`, a 4xx is not; a write repeated after a 401 reaches Central once; every `CentralFailure` case from its status; an HTML 503 gives no Central code; a 200 that is not JSON is `central_unexpected_response`; connect and total timeouts are set on every request; `it('keeps the password, the session token and an app-user token out of the exception and the log')` |
| `Central/EndpointsTest` | Request method and URL of each endpoint method; `find()` is null on 404; `delete`, `revoke`, `unassign` accept 404; `assign` accepts 409.3; the role in every assignment URL is `app-user`. Holds the three restored `OdkFormServiceTest` cases |
| `Operations/OperationFailureTest` (extended) | `fromThrowable()` for `CentralRequestFailed`, `ProvisioningRefused` and a Central `MissingPrecondition`; `global` and `cause_key`; every new code has a sentence |
| `Central/CheckCopyTest` | `form_id` and `version` are set; a workbook with no settings sheet gains one; the source file's checksum is unchanged; the survey and choices cells are the same |
| `Central/CentralWorkbookCheckerTest` | Not configured: `NotConfigured`, no request; first check creates the form with `publish=false&ignoreWarnings=false`; second replaces the draft; 400.15 → `Rejected`; 400.16 → `Passed` with warnings and one request; 409.3 on create → one `replaceDraft`; timeout, 503 and a lost answer → `Unavailable` with one upload; the platform project is ensured once; Central's text is redacted; transaction level is the suite's own |
| `Jobs/ImportTemplateJobTest` (extended) | `central_check_unavailable` for `not_configured` and `unavailable`: template, revision pointer and content unchanged, failure `global`. One end-to-end import with the real checker and the fake |
| `Central/ProjectProvisionerTest` | `it('creates the project on the first request and nothing on the second')`; `it('adopts the project Central already has when the local write was lost')`; `it('adopts the project Central made when the answer was lost, without a second POST')`; the configured platform project is adopted, and a missing one is the precondition; `project_missing_on_central`; `project_archived` (both sides); inactive owner; no transaction is open during any request; the name and marker rules of `ProjectIdentity` (replacing the four name cases of `OdkProjectServiceTest`) |
| `Central/ConcurrentProvisioningTest` | With `TwoConnections` and no wrapping transaction: the lock held on the second connection gives `provisioning_busy`; `it('lets two first callers converge on one project')` (the other caller finishes during the `POST`, the guarded update yields, one row, the orphan logged); the same for the shared app user |
| `Central/NoProvisioningOnOwnerCreationTest` | `it('makes no request to Central when an owner is created')` |
| `Actions/EnsureProjectTest` | `expectGuarded()` for both scopes |
| `Central/AppUserProvisionerTest` | `it('creates the app user without giving it a role on the project')` (the restored P1 case); one shared app user for two calls; a lost answer adopts by name and stores the listed token; an app user revoked on Central is replaced; rows for every form of the owner; the token is stored encrypted and absent from `toArray()` |
| `Central/FormAccessTest` | Not published: no request; assigns the shared and the named enumerators, stamps `central_assigned_at`; a second call sends one `GET` and no write; an assignment present on Central with an empty stamp is stamped without a `POST`; removes an assignment the platform no longer wants; leaves an unknown actor; never a project-level assignment |
| `Actions/CreateEnumeratorAppUserTest`, `SetAppUserFormsTest`, `RevokeAppUserTest`, `EnsureAppUserTest`, `ReadAppUserCredentialTest` | `expectGuarded()`; another owner's form or app user is refused; each refusal reason; the no-op cases; revoke is Central first and idempotent after a crash on either side; the credential's server URL and settings; refused once revoked |
| `Architecture/CentralTransportTest`, `AppUserTokenTest` | `Http::` only in the client and sessions; `->token` only in `Central\` and the credential action |

Reference app (`apps/reference/tests/Feature/Access`): the seeded profiles against `EnsureAppUser`, `CreateEnumeratorAppUser` and `RevokeAppUser` (allowed, denied, another team's user) over `Http::fake`; an import with `ODK_URL` unset fails with `central_check_unavailable`.

### 9.4 Restored skips

`grep -rn "restoreIn('C5'" packages apps/reference/tests` found five before C5a and finds none after C5b.

| Test | Restored as |
| --- | --- |
| `Unit/Services/OdkProjectServiceTest.php:119` "createProjectAppUser creates the app user without giving it a role on the project" (P1 / L91) | `AppUserProvisionerTest`, unskipped, asserting `projectRolesOf() === []`. C5b. The ledger gives L91 to C6: this is C5's own test, not the row's final proof |
| `Unit/Services/OdkFormServiceTest.php:78` draft details (L88) | `EndpointsTest`: `FormsEndpoint::draft()` requests `GET …/forms/{id}/draft` and reads `xmlFormId`, `draftToken`, `version`. C5a |
| `Unit/Services/OdkFormServiceTest.php:145` and `:157` delete form (L88, P17) | `EndpointsTest`: `FormsEndpoint::delete()` sends `DELETE` and accepts 404. C5a. P17 reviewed: nothing in C5 deletes a form on Central; C6 calls `delete()` from `DeleteForm` only after the local delete has committed, and proves the order there |
| `Unit/Scenarios/PostPublishIngestionScenarioTest.php:603` step 23 (P20 / L88) | Split. The transport half is unskipped in C5a: after `invalidateSessions()` a client `GET` of the form's feed succeeds and `sessionsOpened()` is 2. The "finishes the poll" half stays skipped as `restoreIn('C9', 'P20 / L94', …)`, because there is no pull before C9 |

The old files `OdkProjectServiceTest`, `OdkFormServiceTest` (its C9 cases stay skipped where they are) and `OdkLinkServiceTest` lose the cases listed above to the new files; no expectation is dropped without a replacement named here.

### 9.5 Real ODK Central

A local ODK Central runs in Docker on the development machine (containers `central-*`, nginx on ports 8080 and 8443). The suite is `apps/reference/tests/Central`, run with `cd apps/reference && vendor/bin/pest --testsuite=Central`, and is pointed at it with the scaffold's variables, exported in the shell or added to `.env` by hand: `ODK_E2E_URL=https://<host name of the local certificate>:8443`, `ODK_E2E_USERNAME` and `ODK_E2E_PASSWORD` of a web user made for this purpose with the right to create projects. Its certificate is self-signed: trust its CA locally, never switch verification off. These are separate from `ODK_URL`, which `phpunit.xml` pins to empty, so the `Central` block of `tests/Pest.php` copies the three values into `odk-link.odk.*`, sets `odk-link.odk.project_prefix` to `CentralSandbox::ProjectPrefix` (so every project the package creates passes the sandbox's "only what carries the prefix" rule), and gains the MySQL test database. C5 is the first run of this scaffold: fix what does not match and remove the "unverified" paragraph of its README.

`CentralSandbox` gains `track(int $projectId)` (delete a project the package created), `dropSession(string $token)`, `publishForm(int $projectId, string $workbookPath)` (stands in for C6) and `asAppUser(string $token)` (requests under `/v1/key/{token}`).

| File | Runbook | Checks |
| --- | --- | --- |
| `CentralSmokeTest` (exists) | — | First run of the scaffold |
| `SessionRecoveryTest` | 20 | The client signs in, the sandbox drops that session, the next call succeeds with one new session |
| `ProjectProvisioningTest` | 2 | `EnsureProject` twice gives one project; with the local `central_project_id` cleared it adopts the same project by its marker (also proves `description` is accepted on create); a project deleted on Central gives `project_missing_on_central` |
| `WorkbookCheckTest` | — | `template-v1.xlsx` passes; a question blank in every language is `Rejected` (400.15); a workbook with a warning is `Passed` with it (400.16); a second check replaces the draft; the check form is unpublished. Records the two problem fixtures |
| `AppUserAccessTest` | 1 | Two published forms, the shared app user and one enumerator for form A. With the enumerator's token: the OpenRosa form list names only A; A's definition downloads and B's is refused; a submission to A is accepted and to B refused; listing app users, reading submissions and deleting the project are refused. The shared token sees both. After `RevokeAppUser` the token is refused at once. No project-level role exists for either |

Not run on real Central in C5: a stopped or slow Central (runbook 2 in part, 21), which needs a proxy; the fake covers timeouts, 503 and lost answers. Parallel first requests are proved on MySQL with two connections, since the serialisation is the database's.

### 9.6 Ledger rows

| Row | Passing tests to record |
| --- | --- |
| L87 | `ProjectProvisionerTest` ("creates the project on the first request and nothing on the second", "adopts the project Central already has when the local write was lost"), `ConcurrentProvisioningTest` ("lets two first callers converge on one project", and the shared app user case), `NoProvisioningOnOwnerCreationTest`, real Central `ProjectProvisioningTest` |
| L88 | `CentralClientTest` ("signs in again once on a 401.2 and repeats the request", "retries a GET at most three times with backoff", "never repeats a write", "keeps the password, the session token and an app-user token out of the exception and the log"), `ProjectProvisionerTest` ("adopts the project Central made when the answer was lost, without a second POST"), `CentralSessionsTest`, real Central `SessionRecoveryTest` |
| L91 (C6) | Not closed here. C5 contributes `AppUserProvisionerTest`, `FormAccessTest` and real Central `AppUserAccessTest`; C6 repeats the last with an actual publish |

## 10. Schema fit

| Design says | Built schema | How C5 carries it |
| --- | --- | --- |
| "Credentials cached by endpoint and account" | No table | Cache key derived from the connection; nothing stored in the database |
| "Serialise provisioning per owner or project" | No lock table; C2 chose no operation lock | MySQL named lock, with the unique keys as the guarantee |
| "Repair partial creation" of a project | `central_project_id` nullable, unique `owner_key` | NULL means unfinished. The link back from Central is the marker in the project's `description`, derived from the application key and not stored |
| One shared credential | Unique `shared_key` | As built |
| Partial creation of an app user | `central_id` and `token` nullable | Both NULL means unfinished; found again by display name |
| Display names unique among a project's live app users | No unique key | Checked by the action under the provisioning lock. Two requests that lose the lock could both insert; reconciliation then adopts in id order. A unique key would need a generated column and a migration: not proposed |
| "Limits access to chosen forms"; the shared credential reaches every form | `odk_app_user_forms` | Rows for both kinds; the shared app user's are added by `EnsureAppUser` and by `FormAccess::sync()` |
| "On published forms only" | `odk_forms.published_build_id` | `FormAccess` reads it; nothing new |
| "Resume unfinished access" | `central_assigned_at` | As built |
| "`RevokeAppUser` invalidates access" | `revoked_at`, `token` nullable | Stamp, clear the token, delete the form rows |
| The template's check form | `odk_templates.central_form_id` | Existence on Central is read each time, never stored |

No column is added, and no migration is proposed.

## 11. Open questions

Each has a default, so nothing blocks implementation. None needs the product owner before work starts; 1 and 2 change what users see and are worth a glance at review.

| # | Question | Default taken | Alternative |
| --- | --- | --- | --- |
| 1 | With no reachable ODK Central no template can be imported (decided for C3 on 2026-12-21: "from then an unavailable Central is a failure"). This now includes a host with no `ODK_URL`, local development and the reference app | Fail closed, no opt-out key. Suites bind a passing checker | An `import.central_check = skip` key for development hosts, as the C3 design first proposed |
| 2 | Which forms the shared app user reaches | Every published form of its owner, automatically, including forms created later | Named forms only, as for an enumerator, chosen by the team |
| 3 | `EnsureAppUser(owner, scope)` in the design | No `scope` argument: it ensures the shared credential only | Keep the argument and refuse `enumerator` |
| 4 | How a project on Central is recognised as this installation's | A marker line in the project's `description`, an HMAC of the owner key under `APP_KEY`. Rotating the key only affects creations that were interrupted before it | A new `odk.installation` config value; or the marker in the project name if Central refuses `description` on create (checked on the first real run) |
| 5 | A provisioned project that Central no longer has | Refuse with `project_missing_on_central`; never recreate by itself | Recreate and mark every form of the owner stale |
| 6 | Project name on Central | `{project_prefix} - {owner name}`, set once, not renamed with the owner | Rename on each `EnsureProject` when the name differs (one more write) |
| 7 | The check form after `DeleteTemplate` | Left on Central: a draft-only form in the platform project that nothing reads | Delete it after the local delete commits, best effort |
| 8 | Scripted `FakeCentralWorkbookChecker` (the C3 design said to replace it with the real class against the fake) | Keep it for the import job's own tests, which script timing and transaction levels; the real class has its own test file and one end-to-end import | Remove it and drive every import test through `FakeOdkCentral` |
| 9 | Who may read a credential (the QR content) | `appUsers.manage` with View | Require Change |
| 10 | An app-user assignment on Central for an actor the platform does not know | Left alone and logged | Remove it: the platform is the only publisher |
| 11 | Sign-in check in `odk-link:check` | Add `central.sign_in` (warning) and `central.platform_project` (error) | Leave the command without network checks |
| 12 | Serialisation by MySQL named lock | Use it; a connection pooler that multiplexes sessions would weaken it to the unique keys, which still converge | `Cache::lock()`, which depends on the host's cache store |
| 13 | Display name of the shared app user, which Central records as the submitter | Config `odk.shared_app_user_name`, default `Shared access` | The owner's name |

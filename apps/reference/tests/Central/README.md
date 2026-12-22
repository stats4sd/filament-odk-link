# Real ODK Central scenario suite

An opt-in Pest suite that drives a real ODK Central from the reference app. It exists so the round-two runbook can be replayed the same way each time, on projects that the run creates and deletes itself.

**Status: verified.** The suite was first run on 2026-12-22 against a local ODK Central v2026.3.1 in Docker, with the smoke step and the four C5 files below (20 tests). The seven C6 files were added and run against the same server the same day: 34 tests pass. What ODK Central showed that the package's fake and fixtures did not have is listed under "As verified on ODK Central" in the [C5 implementation design](../../../../docs/plans/2026-12-22-part-c-c5-implementation.md) and in the [C6 implementation design](../../../../docs/plans/2026-12-22-part-c-c6-implementation.md). The sandbox's safety rules (it deletes only what it created or was told the package created, and only while the name still carries the prefix) and the cleaning of a recorded answer are also covered against a faked HTTP client in `tests/Feature/CentralSandboxTest.php`.

## What is here

| File | What |
| --- | --- |
| `Support/CentralSandbox.php` | Signs in with `POST /v1/sessions`, creates projects named `odk-link-e2e-<YYYYMMDD-HHMMSS>-<random>`, deletes them again, ends the session. `configurePackage()` points the package at the same server and account and sets `odk-link.odk.project_prefix` to `odk-link-e2e-`, so a project the package creates carries the prefix; `track()` takes such a project over for deletion. `dropSession()` ends another session (the platform's, or an app user's, which is ODK Central's "Revoke access"), `asAppUser()` sends requests under `/v1/key/{token}` and `submitAsAppUser()` one OpenRosa submission. For C6 it reads what ODK Central holds for a form, so a test asserts the server's state and not the package's record of it: `versionsOf()` (the published versions, oldest first), `draftOf()` (the draft's version, a digest of its draft token and the MD5 of each file) and `draftSubmissionCount()`; `submitToDraft()` sends one test submission to the address `ReadDraftCredential` gives. It uploads and publishes no form itself: `publishForm()`, which stood in for the publish of C6, is gone. It reads the project list only to name the projects that carry the prefix (`disposableProjects()`), edits no project, and refuses to delete one whose name lacks the prefix. A request that carries a token in its address never uses `throw()`, so no token reaches an exception |
| `Support/CentralExchanges.php` | Every request a test sent, as `METHOD /route` with tokens replaced (`$this->exchanges`), an app user's under `/key/` and a draft's under `/test/` included, for "one new sign-in", "no second project" and "an unchanged publish sends no write". With `ODK_E2E_RECORD_DIR` set it also writes each answer, cleaned, for the core fixtures |
| `Support/XlsForm.php` | Small synthetic workbooks written to temporary files: one that converts, one with an unlabelled question, one with a warning |
| `Support/TeamForms.php` | What the C6 files share, all of it through the package's actions: the core's `template-v1.xlsx` imported with `ImportTemplate` (so ODK Central checks it) and its three files supplied, a small template of one question, a team's form (`CreateForm`), `DeployDraft` and `PublishForm` started as the system on the synchronous queue, and one change of a team's own (a hidden district) |
| `CentralSmokeTest.php` | Authenticate, create a disposable project, read it back, delete it, confirm it is gone |
| `SessionRecoveryTest.php` | Runbook 20. The platform's session is ended on ODK Central: the next read, and the next write, sign in once and succeed |
| `ProjectProvisioningTest.php` | Runbook 2. `EnsureProject` twice gives one project, named and marked; a lost local id is adopted by the marker; a project deleted on ODK Central is `project_missing_on_central` and is not recreated; the platform's own project |
| `WorkbookCheckTest.php` | The check form is created, never published, and its draft replaced by a second check; the core's `template-v1.xlsx` passes with ODK Central's warning; 400.15 is `Rejected` with ODK Central's words; 400.16 is `Passed` with the warning; 409.3 for a form id that is taken |
| `AppUserAccessTest.php` | Runbook 1. Two forms the package published with `PublishForm`, the shared app user and an enumerator: what each token lists, downloads and submits, what an app user is refused, no role on the project, `SetAppUserForms`, a repeated assignment and removal, `RevokeAppUser`, and the shared app user replaced after "Revoke access" |
| `DraftDeployTest.php` | Runbook 3. From a fresh install through actions only: the team's project is made by the deploy, the draft has the build's version, its three files with the build's MD5s, and the stored schema is ODK Central's field list. An unchanged deploy sends no write. After a change, the draft is replaced and only the file whose bytes changed is uploaded |
| `InterruptedDeployTest.php` | Runbook 3 (F30). The build is put back to `built` and the form's draft pointer cleared, as a worker that died would leave them: the next deploy adopts the form and draft ODK Central has and sends no write |
| `WarningsTest.php` | A team's form of the core template is answered with 400.16 (the regional language): the warning is kept in the run's `context.central_warnings` and the workbook is sent exactly twice |
| `DraftSubmissionTest.php` | Runbook 4. Two test submissions at the address `ReadDraftCredential` gives are accepted (201) and listed on the draft |
| `PublishTest.php` | Runbook 5. `PublishForm` on a deployed draft sends two writes, the publication and the new draft: one live version, a draft of the same version with the same files and a new draft token that the package holds, both pointers on one build. A form never deployed is published in one run and reaches the owner's shared app user |
| `RepeatPublishTest.php` | Runbook 6. An unchanged publish sends no write and makes no version; a changed form deployed and published makes a second; a change of the data mapping alone makes exactly one more |
| `DeleteFormTest.php` | Runbook 25. A published form with a submission on ODK Central is refused (`submissions_on_central`) and nothing is removed; without one it is deleted here and then on ODK Central; a form with only a draft is deleted with its test submissions |
| `tests/Pest.php` (the `Central` block) | Skips every test in this directory unless the three variables below are set; refreshes the MySQL test database; gives each test `$this->central` and `$this->exchanges`; points the package at the server; afterwards deletes every project the test or the package created (every `odk_projects.central_project_id`) and ends the session, including after a failed test |

The suite uses the MySQL test database of the `Feature` suite (`RefreshDatabase`), because the package records projects, app users and forms. `phpunit.xml` pins `APP_KEY`, so the marker of a project is the same in every run: a project a killed run left behind is adopted, and then deleted, by the next run for the same owner id.

## Running it

Use a Central you can afford to break: a local Docker install or a dedicated test server, with a web user kept for this purpose that may create projects (the verified run used an administrator). Do not use a server that holds real data. The suite lists every project the account can see, to find a project by its marker, and changes only projects named `odk-link-e2e-…`. A run killed part-way (a fatal error, not a failed test) can leave a project behind; anything named `odk-link-e2e-…` is safe to delete by hand, and `CentralSandbox::disposableProjects()` names them.

Add to `.env` by hand (agent tooling cannot read or write `.env`), or export in the shell:

```
ODK_E2E_URL=https://central.local
ODK_E2E_USERNAME=e2e@example.org
ODK_E2E_PASSWORD=...
```

```bash
cd apps/reference
vendor/bin/pest --testsuite=Central
```

- These are separate from `ODK_URL`, `ODK_USERNAME` and `ODK_PASSWORD`, which `phpunit.xml` pins to empty so the default suite can never reach a server.
- `vendor/bin/pest`, `composer test` and CI run only the `Feature` suite (`defaultTestSuite` in `phpunit.xml`).
- With the variables unset, `--testsuite=Central` reports every test as skipped. It still needs the MySQL test database.
- A local Central with a self-signed certificate will fail TLS verification. Trust its CA locally; do not switch verification off in the helper.
- Do not run two copies of the suite against one server and one database at the same time: they share the test database and, through the pinned `APP_KEY`, the markers of their projects.

### Recording answers for the core fixtures

```bash
mkdir -p /somewhere/outside/the/repository
ODK_E2E_RECORD_DIR=/somewhere/outside/the/repository vendor/bin/pest --testsuite=Central
```

Each answer is written as one JSON file (request, status, content type, body) and the server's `version.txt` beside them. No request body or header is written. In an answer, every `token`, `csrf`, `draftToken`, `enketoId` and e-mail value is replaced, as are a token inside an address, any sixty-four-character secret, the account name, the password and the server's host name. Ids, names, `acteeId`s and times are the server's own: replace them by hand before a file becomes a fixture, as [the fixtures README](../../../../packages/odk-link-core/tests/fixtures/README.md) says. Delete the directory afterwards.

## Runbook: the round-two steps and where each becomes a check

The [round-two review](../../../../docs/code-reviews/2026-12-01-package-review-round-2.md#part-4-evidence-runs) ran 29 steps (0 to 28) against Central v2026.3.1 by hand, with scratch migrations, tinker and manual Central edits. The table lists each step, the [Part C](../../../../docs/plans/2026-12-01-part-c-redesign.md) milestone whose merge makes it an executable acceptance check, and whether the redesign supersedes it. "Check" describes the corrected behaviour to assert, not the defect that was measured.

Status values: **Deferred** (not executable until the milestone lands), **Superseded** (the behaviour is removed or replaced; the row says what is checked instead), **Done** (executable now). A row whose package side has landed while its real-Central check is still owed says so and names the test file the check will be.

| # | Step in the review | Findings | Milestone | Status | Check when it lands |
| --- | --- | --- | --- | --- | --- |
| 0 | `migrate:fresh --seed` on MySQL | F39 | C1, then C2 | Done for migrate and seed (the default suite runs on MySQL). Rollback deferred to C2 | C2: migrate, roll back, migrate again on the fresh schema |
| 1 | Create teams; what the app user may do on Central | P1, P6 | C5, with a real publish in C6 | **Done**: `AppUserAccessTest.php` (7 tests), on forms the package published with `PublishForm` (L91), and `PublishTest.php` for the shared app user of a form published in one run | Credentials list, download and submit only the granted forms; revocation works; no project-level role exists. Recorded: a submission to a form the app user was not given is refused with 401 on the OpenRosa route, where the REST routes answer 403.1 |
| 2 | Central unavailable during team creation | P22 | C5 | Superseded in part: projects are provisioned on demand, not in the owner `created` hook. **Done** for what a running ODK Central can show: `ProjectProvisioningTest.php` (4 tests). A stopped or slow ODK Central, and two first callers at once, are proved against the fake and on two MySQL connections only (core `Unit/Central/ProjectProvisionerTest`, `ConcurrentProvisioningTest`, `NoProvisioningOnOwnerCreationTest`) | `EnsureProject` twice gives one project; with the local id cleared the same project is adopted by its marker; a project deleted on Central gives `project_missing_on_central`. A stopped or slow Central needs a proxy and is not planned here |
| 3 | Link sections, deploy drafts | F9 | C6 (module selection from C4) | **Done**: `DraftDeployTest.php` (3 tests), `InterruptedDeployTest.php` (1 test, F30) and `WarningsTest.php` (1 test). A worker killed between two requests, and an answer that was lost, are proved against the fake only (core `Unit/Central/DraftDeployerTest`, `Unit/Jobs/DeployDraftJobTest`) | A draft deploys from a fresh install through actions, with no schema edits or tinker |
| 4 | Two draft submissions | | C6 | **Done**: `DraftSubmissionTest.php` (1 test), and one more submission to the draft restored after a publish in `PublishTest.php` | Draft submissions are accepted on the deployed draft |
| 5 | Publish | F7, F10 | C6 | **Done**: `PublishTest.php` (2 tests). A publish killed part-way and resumed is proved against the fake only (core `Unit/Jobs/PublishFormJobTest`) | One live version, correct access, draft restored |
| 6 | Publish again with no changes | F7, M1 | C6 | **Done**: `RepeatPublishTest.php` (3 tests) | An unchanged publish creates no new Central version and no duplicate rows |
| 7 | Full submission: geopoint, nested repeats, zeros, `select_multiple`, photo | P11, P12 | C9 | Deferred | Location stored; repeats, zeros and multiples correct; host callback runs after media |
| 8 | Submission whose choice list cannot be resolved | P10 | C9 | Deferred | Ingestion does not fatal and leaves no empty root |
| 9 | Photo arrives after the poll | P12 | C9 | Deferred | A delayed photo is fetched by a later poll |
| 10 | Two polls at once, 20 new submissions | P5, P8 | C9 | Deferred | Concurrent pulls give exactly 20 records and neither crashes |
| 11 | Edit on Central | P8 | C9 | Deferred | A staff correction on Central updates the one record; no doubled tree, no repeated photo |
| 12 | Host processor throws once | P8 | C9 | Deferred | Callback replay is idempotent |
| 13 | Reject one, delete one on Central | P15, D12 | C9 | Deferred | Rejected state and hard deletion are mirrored |
| 14 | Delete locally, then edit on Central | P14 | C9 | Deferred | The poll keeps working; behaviour for the edited submission follows the C9 deletion rules |
| 15 | Template v2, with one v1 and one v2 submission | P9, F26b, F27 | C9 (needs C3 replacement and C6 publish) | Deferred | An older form version arriving after a new publish keeps its values under its own build definition |
| 16 | Version published directly on Central | P13 | C9 | Superseded in part: external form reconciliation is out of the first release | Submissions for an unknown build version are stored and flagged, not dropped |
| 17 | Enketo edit, return route, timezone, guest update route | P2, P31 | C2 (route removed), C9 (corrections) | Superseded: platform submission editing is deferred and the guest update route is removed | C2: the route is absent. C9: a submission corrected on Central ingests correctly in a non-UTC host |
| 18 | Another team's lookup record in a form's data | P3 | C8 | Deferred | Owner-filtered CSVs contain only the owner's and the shared records |
| 19 | Entity list missing on Central | P23 | C8 | Deferred | A draft is not published without its linked list; first and subsequent deploys attach it |
| 20 | Platform session invalidated | P20 | C5 | **Done**: `SessionRecoveryTest.php` (2 tests: a read and a write after the session was ended on ODK Central) | The client recovers the session on the next call, with one new sign-in |
| 21 | 503 during a pull | P20, P12 | C5 (transport), C9 (pull) | Transport side landed in C5, proved against the fake only (core `Unit/Central/CentralClientTest`: timeouts on every request, bounded retries of a read, a write never repeated). Not run on a real ODK Central, and no file is planned for it: a 503 or a timeout needs a proxy in front of Central (not tested in round two). The pull is deferred to C9 | Bounded timeouts; a failed pull resumes with no missing attachments |
| 22 | Worker restarted mid-job | P8, P12 | C9 | Deferred | No duplicate tree after a killed processing job; a killed pull loses no photo |
| 23 | 5,000 submissions | P25 | C9, final proof at release readiness | Deferred | 2,000 within default per-job limits, a metadata-only repeat poll measured in kilobytes, stress at 5,000 |
| 24 | Archive just after an upload | P19 | C9 | Deferred | Collection is closed before the final pull; the last upload is ingested |
| 25 | Delete a form with submissions | P17, F13 | C2 (deletion guards), C6 (the delete on ODK Central), C9 (archive) | **Done** for a form with submissions on ODK Central: `DeleteFormTest.php` (3 tests). A delete ODK Central refuses after the local commit is proved against the fake only (core `Unit/Actions/DeleteFormTest`). Archiving and a soft-deleted owner stay with C9 | The delete is refused or completes on both sides in a safe order. A soft-deleted owner needs `SoftDeletes` on the reference `Team` |
| 26 | Export | P26, P32 | C10 | Deferred | Multi-version sheet with parent links and system columns, no duplicates, owner isolation |
| 27 | `ODK_URL` unset | P21 | C5 (client), C9 (scheduled pull) | Client half **Done** in C5, and needs no Central by its nature: core `Unit/Central/CentralConnectionTest` and reference `tests/Feature/Templates/ImportTemplateTest.php` (an import with `ODK_URL` unset fails with `central_check_unavailable` and sends nothing). The scheduled pull is deferred to C9 | Local-only mode fails clearly once, with no connection error per form |
| 28 | Quiet pull, then poll | P14 | C2 (command removed), C9 | Superseded: `odk:get-submissions-quietly` is removed in C2 | C9: a repeated pull of the same submissions creates no second record |

**C5 on a real ODK Central.** C5 (the Central client, projects, the workbook check, app users and form access) was built against the package's fake and then run here on 2026-12-22 against ODK Central v2026.3.1: `SessionRecoveryTest.php` (step 20), `ProjectProvisioningTest.php` (step 2), `WorkbookCheckTest.php` and `AppUserAccessTest.php` (step 1) pass: 19 tests, 20 with the smoke step. The same run recorded the C5 fixtures in `packages/odk-link-core/tests/fixtures/central`. Still owed from C5, because a running ODK Central cannot show them: a stopped or slow server and a lost answer (a proxy is needed; the fake covers them), and parallel first requests (proved on two MySQL connections). Form access on a form the package itself published (L91) was owed to C6 and is now run (below). Section 9.5 and "As verified on ODK Central" of the [C5 implementation design](../../../../docs/plans/2026-12-22-part-c-c5-implementation.md#95-real-odk-central) have the detail.

**C6 on a real ODK Central.** C6 (builds, deploying a draft, publishing, deleting a form on ODK Central) was built against the package's fake and then run here on 2026-12-22 against ODK Central v2026.3.1: `DraftDeployTest.php`, `InterruptedDeployTest.php` and `WarningsTest.php` (step 3), `DraftSubmissionTest.php` (step 4), `PublishTest.php` (step 5), `RepeatPublishTest.php` (step 6), `DeleteFormTest.php` (step 25) and `AppUserAccessTest.php` on forms published by `PublishForm` (step 1) pass: 14 new tests, 34 in the suite. The run found one defect in the package (a form that has only a draft was taken as published, because ODK Central describes such a form as its draft) and recorded the form, field and attachment fixtures. Still owed from C6, because a running ODK Central cannot show them: a worker killed between two requests, an answer that was lost and a 409.6 (the fake covers them), and a deploy and a publish racing (proved on two MySQL connections). "As verified on ODK Central" in the [C6 implementation design](../../../../docs/plans/2026-12-22-part-c-c6-implementation.md) has the detail.

Not on the list above but required by the plan's real-Central release check: recovery after worker loss at scale, and the end-to-end pass with four roles, two teams and three queue workers. Those run at "Verification and release readiness", after step 7c.

Round two also did twelve things by hand that an admin could not do from the application (delete an orphan Central form, create lookup records, attach languages, link sections, attach a static file, `queue:retry`, restore a soft-deleted submission, insert a version row, switch Web Forms off, clear the cached token, re-open an archived form, re-project a submission). A step counts as an executable check only when it needs none of them.

## Adding a step

- One test file per runbook step or closely related group, named for the behaviour.
- Create every Central object inside a project from `$this->central->createDisposableProject()`, or one the package made through `EnsureProject` (the `Central` block deletes those). Never address a project by a fixed id.
- Never hand a token to an expectation, and never call `throw()` on a request that has one in its address: a failure message would print it.
- When a step lands, change its row above to **Done** and name the test file.

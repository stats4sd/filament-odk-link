# Real ODK Central scenario suite

An opt-in Pest suite that drives a real ODK Central from the reference app. It exists so the round-two runbook can be replayed the same way each time, on projects that the run creates and deletes itself.

**Status: scaffold, unverified.** `CentralSandbox` and the smoke step were written against the documented Central REST API on a machine with no Central running. Nothing here has been executed against a live server. The first person to run it is verifying it; fix what does not match and remove this paragraph. The sandbox's safety rules (it deletes only what it created, and only while the name still carries the prefix) are covered against a faked HTTP client in `tests/Feature/CentralSandboxTest.php`, which says nothing about a live Central.

## What is here

| File | What |
| --- | --- |
| `Support/CentralSandbox.php` | Signs in with `POST /v1/sessions`, creates projects named `odk-link-e2e-<YYYYMMDD-HHMMSS>-<random>`, deletes them again, ends the session. It never lists, edits or deletes a project it did not create, and refuses to delete one whose name has lost the prefix. |
| `CentralSmokeTest.php` | One step: authenticate, create a disposable project, read it back, delete it, confirm it is gone. |
| `tests/Pest.php` (the `Central` block) | Skips every test in this directory unless the three variables below are set; gives each test `$this->central`; deletes created projects and ends the session afterwards, including after a failed test. |

The suite uses no database and none of the package code yet. Later milestones add steps that go through the application (see the runbook); those will need the MySQL test database as well.

## Running it

Use a Central you can afford to break: a local Docker install or a dedicated test server, with a web user kept for this purpose. Do not use a server that holds real data. A run killed part-way can leave a project behind; anything named `odk-link-e2e-…` is safe to delete by hand.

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
- With the variables unset, `--testsuite=Central` reports every test as skipped.
- A local Central with a self-signed certificate will fail TLS verification. Trust its CA locally; do not switch verification off in the helper.

## Runbook: the round-two steps and where each becomes a check

The [round-two review](../../../../docs/code-reviews/2026-12-01-package-review-round-2.md#part-4-evidence-runs) ran 29 steps (0 to 28) against Central v2026.3.1 by hand, with scratch migrations, tinker and manual Central edits. The table lists each step, the [Part C](../../../../docs/plans/2026-12-01-part-c-redesign.md) milestone whose merge makes it an executable acceptance check, and whether the redesign supersedes it. "Check" describes the corrected behaviour to assert, not the defect that was measured.

Status values: **Deferred** (not executable until the milestone lands), **Superseded** (the behaviour is removed or replaced; the row says what is checked instead), **Done** (executable now). A row whose package side has landed while its real-Central check is still owed says so and names the test file the check will be.

| # | Step in the review | Findings | Milestone | Status | Check when it lands |
| --- | --- | --- | --- | --- | --- |
| 0 | `migrate:fresh --seed` on MySQL | F39 | C1, then C2 | Done for migrate and seed (the default suite runs on MySQL). Rollback deferred to C2 | C2: migrate, roll back, migrate again on the fresh schema |
| 1 | Create teams; what the app user may do on Central | P1, P6 | C5, with a real publish in C6 | Package side landed in C5, proved against the fake only (core `Unit/Central/AppUserProvisionerTest`, `Unit/Central/FormAccessTest`, `Unit/Actions/RevokeAppUserTest`; reference `Feature/Access/AppUsersTest`). The real-Central check is still owed: it will be `AppUserAccessTest.php` | Credentials list, download and submit only the granted forms; revocation works; no project-level role exists |
| 2 | Central unavailable during team creation | P22 | C5 | Superseded in part: projects are provisioned on demand, not in the owner `created` hook. Package side landed in C5, proved against the fake and on two MySQL connections (core `Unit/Central/ProjectProvisionerTest`, `ConcurrentProvisioningTest`, `NoProvisioningOnOwnerCreationTest`). The real-Central check is still owed: it will be `ProjectProvisioningTest.php` | `EnsureProject` twice gives one project; with the local id cleared the same project is adopted by its marker; a project deleted on Central gives `project_missing_on_central`. A stopped or slow Central needs a proxy and is not planned here |
| 3 | Link sections, deploy drafts | F9 | C6 (module selection from C4) | Deferred | A draft deploys from a fresh install through actions, with no schema edits or tinker |
| 4 | Two draft submissions | | C6 | Deferred | Draft submissions are accepted on the deployed draft |
| 5 | Publish | F7, F10 | C6 | Deferred | One live version, correct access, draft restored |
| 6 | Publish again with no changes | F7, M1 | C6 | Deferred | An unchanged publish creates no new Central version and no duplicate rows |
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
| 20 | Platform session invalidated | P20 | C5 | Package side landed in C5, proved against the fake only (core `Unit/Central/CentralClientTest`, `CentralSessionsTest`). The real-Central check is still owed: it will be `SessionRecoveryTest.php` | The client recovers the session on the next call, with one new sign-in |
| 21 | 503 during a pull | P20, P12 | C5 (transport), C9 (pull) | Transport side landed in C5, proved against the fake only (core `Unit/Central/CentralClientTest`: timeouts on every request, bounded retries of a read, a write never repeated). No real-Central file is planned for it: it needs a proxy in front of Central (not tested in round two). The pull is deferred to C9 | Bounded timeouts; a failed pull resumes with no missing attachments |
| 22 | Worker restarted mid-job | P8, P12 | C9 | Deferred | No duplicate tree after a killed processing job; a killed pull loses no photo |
| 23 | 5,000 submissions | P25 | C9, final proof at release readiness | Deferred | 2,000 within default per-job limits, a metadata-only repeat poll measured in kilobytes, stress at 5,000 |
| 24 | Archive just after an upload | P19 | C9 | Deferred | Collection is closed before the final pull; the last upload is ingested |
| 25 | Delete a form with submissions | P17, F13 | C2 (deletion guards), C9 (archive) | Deferred | The delete is refused or completes on both sides in a safe order. A soft-deleted owner needs `SoftDeletes` on the reference `Team` |
| 26 | Export | P26, P32 | C10 | Deferred | Multi-version sheet with parent links and system columns, no duplicates, owner isolation |
| 27 | `ODK_URL` unset | P21 | C5 (client), C9 (scheduled pull) | Client half landed in C5 and needs no Central: core `Unit/Central/CentralConnectionTest` and reference `tests/Feature/Templates/ImportTemplateTest.php` (an import with `ODK_URL` unset fails with `central_check_unavailable` and sends nothing). The scheduled pull is deferred to C9 | Local-only mode fails clearly once, with no connection error per form |
| 28 | Quiet pull, then poll | P14 | C2 (command removed), C9 | Superseded: `odk:get-submissions-quietly` is removed in C2 | C9: a repeated pull of the same submissions creates no second record |

**Owed from C5.** C5 (the Central client, projects, the workbook check, app users and form access) was built and tested against the package's fake, with no credentials for a real ODK Central. None of the following exists yet, and nothing in this directory has been run: `SessionRecoveryTest.php` (step 20), `ProjectProvisioningTest.php` (step 2), `WorkbookCheckTest.php` (a workbook that passes, one rejected with 400.15, one passed with a 400.16 warning; it also records the two problem fixtures), `AppUserAccessTest.php` (step 1, on a form published by hand until C6 publishes one), and the `CentralSandbox` additions they need (`track()`, `dropSession()`, `publishForm()`, `asAppUser()`), with the `Central` block of `tests/Pest.php` copying the three `ODK_E2E_*` values into `odk-link.odk.*` and setting `odk-link.odk.project_prefix` to the sandbox prefix. Section 9.5 of the [C5 implementation design](../../../../docs/plans/2026-12-22-part-c-c5-implementation.md#95-real-odk-central) specifies each. The first run also records the C5 fixtures in `packages/odk-link-core/tests/fixtures/central`, which are written from the API reference.

Not on the list above but required by the plan's real-Central release check: recovery after worker loss at scale, and the end-to-end pass with four roles, two teams and three queue workers. Those run at "Verification and release readiness", after step 7c.

Round two also did twelve things by hand that an admin could not do from the application (delete an orphan Central form, create lookup records, attach languages, link sections, attach a static file, `queue:retry`, restore a soft-deleted submission, insert a version row, switch Web Forms off, clear the cached token, re-open an archived form, re-project a submission). A step counts as an executable check only when it needs none of them.

## Adding a step

- One test file per runbook step or closely related group, named for the behaviour.
- Create every Central object inside a project from `$this->central->createDisposableProject()`. Never address a project by a fixed id.
- When a step lands, change its row above to **Done** and name the test file.

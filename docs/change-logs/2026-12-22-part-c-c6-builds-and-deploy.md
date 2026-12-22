# Part C, C6: immutable builds, deploying a draft and publishing

Implements [C6 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c6-build-deploy-and-publish) under [its implementation design](../plans/2026-12-22-part-c-c6-implementation.md). Two stacked PRs: `part-c/c6a-builds` and `part-c/c6b-deploy-and-publish`.

## Outcome

A form can be sent to ODK Central. A deploy records the form as an immutable build (its XLSForm workbook, the files it carries, the data mapping it was made with), stores the files privately and makes the build the form's draft in its owner's project. A publish makes the draft the live version, gives the owner's app users access to it and puts a draft of the same version back. Every step reads ODK Central before it writes, so a run that failed or was killed is finished by the next one without a second form, a second version or a second upload. An unchanged form is never built or published twice.

**C6 ran against a real ODK Central.** The package tests run against `FakeOdkCentral`, with the concurrency cases on two MySQL connections. The real-Central steps of section 13.5 of the design were then written in `apps/reference/tests/Central` and run on 2026-12-22 against ODK Central v2026.3.1, driving the package's actions end to end: 14 new tests, 34 in the suite, all passing. See "On a real ODK Central" below for what the server showed and what was corrected. The plan's proof "through the reference app on MySQL with three workers" was not run. See "Owed" below.

| Suite | Before C6 | After C6b |
| --- | --- | --- |
| Core | 2,639 passed, 73 skipped | 2,938 passed, 57 skipped |
| Filament | 25 passed, 1 skipped | 25 passed, 1 skipped |
| Reference | 196 passed, 7 skipped | 219 passed, 7 skipped |
| Central (reference app, opt-in) | 20 passed | 34 passed against ODK Central v2026.3.1; 34 skipped when `ODK_E2E_*` are not set |

PHPStan passes in both packages with empty baselines, and Pint passes in the core package and the reference app. The reference app's new tests were written by following their neighbours before the app had a `vendor/` in the C6 working trees; they were run afterwards and needed two corrections (the workbook download is read with `sendContent()`, and the app's stand-in for ODK Central now describes a form that has only a draft as that draft). No migration was added. No `restore in C6` skip remains.

## C6a: builds

- `Forms\Build\FormBuilder::snapshot()` is the one place an `odk_form_builds` row is made, inside a transaction, after locking the template and the form. It resolves the form, makes the owner's data structures (`OwnerDataStructures`: a table and mapping for an owner's repeat, variables for an owner's questions), collects attachments, validates, hashes, and reuses the draft, pending or published build when the hash is the same (L67, L89, L90, M1).
- `ManifestBuilder` and `BuildInputs` give the manifest and two hashes: one of what reaches ODK Central, one of the mapping. Database ids, the revision, timestamps and version numbers are not hashed.
- `XlsformWriter` writes the workbook from the manifest alone: every cell an explicit string, texts under `field::Name (tag)`, a missing text left blank, each list once, the owner's choices last, hidden choices left out, the form's own Central id and title in the settings (L01–L05, L28, L29, F11; it replaces the title rewriting of B12, #132).
- Attachments: `SetAttachmentFile` and `SetAttachmentChoiceList` supply what a template's workbook names. A build carries only the files its own rows refer to (L68). A choice-list CSV comes from the package or from the host's `Contracts\ChoiceListCsvProvider`. A file that comes from an entity list is refused until C8.
- `BuildFiles` stores a build's workbook and files as its own private media, once, and completes a build whose worker died (L37). `BuildProgress` is the only writer of a build's step, progress, schema and timestamps.
- `Forms\FormState` says where a form stands from local rows only: draft and live state, the current operation, the stale mark, the last failure, the snapshot time (L32, L39). `ReadFormState` and `DownloadBuildFile` are the guarded entries.
- Failure codes `form_invalid` and `build_inputs_changed`; problem codes `attachment_source_unavailable` and `choice_list_csv_invalid`; config keys `contracts.choice_list_csv` and `attachments.max_file_kilobytes`.

## C6b: deploy and publish

- `Actions\DeployDraft` (`forms.deploy`) and `PublishForm` (`forms.publish`) start one operation and return; both types share the form's build lock, so a second start is refused (L30). `DeployOwnerDrafts` and `DeployTemplateDrafts` start one deploy per form that needs it, with a shared batch id, and report the forms that are busy, denied or closed.
- `Jobs\DeployDraftJob` and `PublishFormJob` share `Jobs\FormBuildJob`: the owner's project, the form's modules, the synchronous `Events\BuildingForm` hook (L52), then the snapshot. The snapshot is the first statement of its transaction, so it sees every change committed before its locks; an edit after it leaves the form marked (L31).
- `Central\DraftDeployer`: find or create the form (`publish=false`), replace the draft, or restore it from the live version; upload only the files whose MD5 differs; read the schema once; keep the draft token encrypted. A lost answer is one read, never a second write (L64, F30). ODK Central's warnings are kept on the operation and the workbook is sent once more; a rejection is `form_rejected_by_central` (L36).
- `Central\FormPublisher` publishes with the build's explicit version. Then `FormAccess::sync()` (L91), the restored draft, and one final write of both pointers. A repeat publish sends no write (L58, F38, P18); a mapping-only change is one new version (M1).
- `Events\FormDraftDeployed` and `FormPublished` after commit; a deploy never announces a publication (L34, L39). The requester, else the administrators, is told. A failed run gets its consumed stale mark back and releases the lock (L35).
- `Actions\ReadDraftCredential` returns the address and settings a device needs to test a current draft. The draft token is in no log, exception, event, notification or array (`Architecture/DraftTokenTest`).
- `Actions\DeleteForm` refuses a form ODK Central holds submissions for (`submissions_on_central`) and deletes the form there only after the local delete has committed (P17).
- `Unit/Scenarios/DeployAndPublishScenarioTest` runs two teams through deploy, publish, changes, undone changes, a replaced file, a second revision, a new mapping and a killed worker, asserting the fake's state at each step.
- The remaining `restore in C6` skips are restored against the new jobs and endpoints; the export case of the notification pipeline is re-labelled for C10.
- Reference app: a `BuildingForm` listener, the deploy routes in its own `FakedCentral`, and `tests/Feature/Deploy/DeployAndPublishTest.php` on the four seeded profiles.
- Ledger: L01–L05, L28–L32, L34–L39, L52, L57, L58, L61, L64, L67, L68 and L89–L91 name their passing tests. L52, L58, L64 and L91 name the reference-app and real-Central tests that now pass.

## Decisions taken during implementation

The design's "As built in C6a" and "As built in C6b" lists are the full record. The ones that change behaviour:

- A publish sets the draft pointer as well as the published one in its last write. Without it, a change that was deployed, undone and then published left the form pointing at the abandoned draft build.
- `DeployTemplateDrafts` is gated by `templates.publish` on the template, as `DistributeTemplate` is, before it reads a form: its result names forms of every owner. Each form is then asked for with `forms.deploy`, and the ones refused are reported.
- A batch reports closed forms instead of passing over them silently.
- A host's `ChoiceListCsvProvider` is called inside the snapshot's transaction with the form row locked. It could not be moved out without building from tables older than the content they are hashed with. It must be quick and make no request.
- `DeleteForm` counts submissions of the published form only. Test submissions sent to a draft are not counted and go with the draft.
- A failed publish puts the stale mark back even when the draft had already been replaced. The form reads as out of date until the next deploy, which reuses the build.
- `Operations\Redactor` also removes the token of a draft's `/v1/test/<token>` address.

## On a real ODK Central

Run on 2026-12-22 against ODK Central v2026.3.1 with `cd apps/reference && vendor/bin/pest --testsuite=Central`. The design's "As verified on ODK Central" list is the full record; [the suite's README](../../apps/reference/tests/Central/README.md) names each file against its runbook row.

- **Tests.** `DraftDeployTest` (3), `InterruptedDeployTest` (1), `WarningsTest` (1), `DraftSubmissionTest` (1), `PublishTest` (2), `RepeatPublishTest` (3), `DeleteFormTest` (3), and C5's `AppUserAccessTest` (7) now on forms published by `PublishForm`. `CentralSandbox` gained `versionsOf()`, `draftOf()`, `draftSubmissionCount()` and `submitToDraft()` and lost `publishForm()`; `Support/TeamForms.php` holds what the files share.
- **One defect in the package.** ODK Central describes a form that has only a draft as that draft, with the draft's version. `FormPublisher::isLive()` compared the version alone, so publishing a deployed draft found it "live already", published nothing and restored no draft. `RemoteForm::publishedVersion()` is null while `publishedAt` is null, and `FormPublisher` and `DraftDeployer` compare that. The package's own tests caught it as soon as the fake answered as the server does.
- **What the fake had wrong.** A draft that replaces another keeps its draft token (a new one comes only with the draft made after a publication); an attachment upload is answered with the attachment; an attachment without a file has neither `updatedAt` nor `size`; a superseded version has no `enketoId`; a 400.15 has `warnings: null` and no `result`. None of these changed `src/` beyond a comment.
- **Confirmed as assumed.** `POST …/draft` with no body copies the published version with its files; an attachment's `hash` is the MD5 of its bytes; a replaced draft keeps the earlier files by name; `$top=0&$count=true` gives the count with no next link, and 404.1 for a form that has only a draft.
- **Fixtures.** `form.json`, `form-fields.json` and `form-draft-attachments.json` are recorded; `form-draft.json`, `success.json` and `problem-400.16.json` say what was recorded again. `FakeOdkCentralShapeTest` holds the fake to them.
- **The recorder.** `CentralExchanges` now replaces a draft token in an address (`/v1/test/{token}/…`) as it does an app user's.

## Owed

- **What a running ODK Central cannot show.** A worker killed between two requests, a lost answer, a 409.6 and a delete refused after the local commit are proved against the fake only.
- **Not tried on the server.** `DeployOwnerDrafts` and `DeployTemplateDrafts`, a closed form, and a 400.15 on a team's form.
- **Three workers.** The plan's race of real queue workers in the reference app. The lock is the database's and is proved on two connections; the end-to-end pass is the release-readiness check.

## Left for later milestones

- The translation file: C7. Entity lists and their delivery to a draft: C8. Pulls, closing a form, archiving, the final pull before a delete: C9. Export: C10.
- Screens for the draft, publishing and the QR image: step 7b.

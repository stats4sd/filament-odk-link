# Part C, milestone C6: implementation design

**Status**: Completed

C6a and C6b are built. Change log: [docs/change-logs/2026-12-22-part-c-c6-builds-and-deploy.md](../change-logs/2026-12-22-part-c-c6-builds-and-deploy.md). The package tests run against `FakeOdkCentral`, with the concurrency cases on two MySQL connections. The real-Central steps of section 13.5 were then written and run on 2026-12-22 against a local ODK Central v2026.3.1, and the fixtures of section 13.1 recorded from it: see "As verified on ODK Central" below. The reference app's tests of section 13.2 run and pass. **Not shown on a real ODK Central:** a worker killed between two requests, a lost answer and a 409.6 (the fake covers them), and three queue workers racing.

**As built in C6a.** Where this list and the body differ, this list is what the code does.

- **The hash is computed from the manifest.** `BuildInputs::inputHashOf(array $manifest)` and `mappingHashOf(array $mapping)` are public and static, and `BuildInputs::of()` calls them, so a build's stored manifest can be hashed again and gives the stored hash. Everything hashed goes through the new `Imports\Template\Canonical::json()` (normalise, sort keys, encode), because MySQL reorders the keys of a stored JSON object. A closing row is hashed as the type the workbook carries (`end group`, `end repeat`).
- **A blank text is absent.** `ManifestBuilder` drops a text whose value is `''`, so an owner's explicit blank and a missing text give the same manifest, the same hash and the same blank cell.
- **Warnings travel with the snapshot.** `ManifestBuilder::build()` and `BuildInputs::of()` take an optional third argument, the codes of the validator's warnings, kept under `manifest.warnings` and left out of the hash. `BuildSnapshot` has a sixth property, `warnings` (a list of `{code, params}` for `instance_name_dropped` and `default_language_unavailable`), which `FormBuilder` also logs. Writing them to the operation's `context.warnings` is the job's, in C6b.
- **The snapshot's locks.** `FormBuilder::snapshot()` reads the template row with a shared lock, takes `TemplateLock::shared()`, then reads the form row `FOR UPDATE`, before it resolves anything. It must be called before its transaction has made a plain `SELECT`: under repeatable read the transaction's view is fixed by its first plain read, and a view older than the locks would miss a change that committed while the snapshot waited. `Operations::write()` in C6b must keep to that, or read with locks.
- **`OwnerDataStructures::withCommittedVariables()`.** Not in the body. After `ensure()`, the builder reads the variables of any path that still lacks one with a locking read and puts their ids into the definition. Two forms that build at once both try to insert a shared variable; the second insert is ignored, and a plain read in that transaction cannot see the first one's row. Without this the second build froze `variable_id: null` in its mapping. `Forms/Build/ConcurrentBuildTest` holds it on two connections.
- **A file stored without digests is `attachment_missing`.** `AttachmentCollector` never reads a file. A `file` attachment whose media row has no `sha256`, `md5` and `bytes` (stored beside `SetAttachmentFile`) is reported as missing, with the questions that use it.
- **`ChoiceListCsvWriter::accepts()`** is the check of a host's table, separate from `bytes()`. `Contracts\ChoiceListCsv` types its headers and rows loosely (`array<mixed>`) because a host supplies them and the writer checks them.
- **Build files are found by a custom property.** The media library cleans file names, so an attachment's own name is kept in the custom property `attachment` (`BuildFiles::NAME_PROPERTY`) with its `sha256` and `md5`. `BuildFiles::find(FormBuild, ?string): ?Media` is public beside `store()` and `localCopy()`, and `DownloadBuildFile` uses it. The workbook's file name is `{central_form_id}-{number}.xlsx`.
- **`BuildFiles::store()` writes the workbook from `$build->manifest`**, not from the `BuildInputs` in hand, so a reused build whose files were never stored gets the workbook its row records.
- **`DownloadBuildFile` asks the gate itself, first.** `DownloadFile` authorises the media row, but only after the row is found; the action authorises on the build's form before the lookup, so a refused actor cannot learn which files a build has.
- **`BuildProgress` reloads the model** after each guarded `UPDATE` (the five mutable columns only), so the `FormBuild` in the caller's hand is current and never dirty. `reach()` takes an optional array merged into `progress` with `JSON_MERGE_PATCH`; a null value removes its key.
- **`BuildRefused` is read by `OperationFailure::fromThrowable()` already**, with its params (`count`, `name`). The exception exposes `reason()`, `validation()` and a public `params`.
- **`InvalidAttachmentUpload`** carries `unreadable` and `too_large`; its sentences are under `odk-link::forms.attachment_upload`. `SetAttachmentFile` stores with `preservingOriginal()`: the caller's file is left where it is. The original name is kept only as a cleaned note (`original_name`).
- **`SetAttachmentChoiceList` refuses with `OwnerMismatch`** a list of another template, an owner's own list and a retired list.
- **`FormState` reads `draft_token` by existence.** One `json_contains_path(progress, 'one', '$.draft_token')` column on the two pointed builds, never the value. C6b's `DraftTokenTest` has to allow `Forms/FormState.php`, and `DraftDeployer` has to store the token under `progress.draft_token`.
- **`Events\BuildingForm` is defined and not dispatched.** The job that dispatches it before the snapshot is C6b's.
- **`Enums\BuildStep::isBefore()`** is new, for `FormState::$unfinishedPublish`.
- **Tests.** `Forms/Build/BuildProgressTest` and `Forms/Build/ConcurrentBuildTest` are added to the files of section 13.2; the "two forms converge" case of `OwnerDataStructuresTest` is single-connection and the two-connection proof is in `ConcurrentBuildTest`. "Must be called inside a transaction" is asserted there too, because the other files run inside the suite's transaction. `Unit/Exports/XlsformSettingsExportTest.php` is removed and the two skipped cases of `Unit/Services/UpdateXlsformTitleInFileTest.php` are gone, all four expectations held by `XlsformWriterTest` ("writes the stored Central form id and the form's title, never a slug of the title" and "writes the settings in the order of the design and keeps the template's other settings, sorted").

**As built in C6b.** Where this list and the body differ, this list is what the code does.

- **The snapshot sees committed state.** The job takes the snapshot as the first statement of its `Operations::write()` callback. `write()` opens with a locking read of the run's row, which creates no read view under repeatable read, so the snapshot's own locks come before the transaction's first plain `SELECT` and it resolves from everything committed before them. `Central/ConcurrentDeployTest` "builds from a change that committed after the building transaction began and before the snapshot took its locks" proves it on two connections; with a plain read placed before the snapshot the test fails.
- **`ChoiceListCsvProvider` runs inside the snapshot's transaction, with the form row locked. Known limit.** The tables cannot be gathered before the transaction: which CSVs a form needs, and the request each provider gets, come from the resolved form, and a table read before the locks could be older than the content it is hashed with. A provider must be quick and must not make a request. Nothing enforces that.
- **`Jobs\FormBuildJob`** is an abstract base of the two jobs, not in the body. It holds steps 1 to 5 of section 7.2 (owner and form checks, the project, module sync, the `BuildingForm` hook, the snapshot and its files), which a publish runs unchanged.
- **A publish sets the draft pointer in its final write.** The body moves `draft_build_id` only in the deploy steps. A publish that reuses the published build while the pointer is elsewhere (a change deployed, then undone, then published) would have left the pointer on the abandoned build, so the final write sets both pointers. `PublishFormJobTest` "makes the published build the draft again when a deployed change is undone and the form is published".
- **`FormPublished` is emitted only by the run that moves the build to `draft_restored`.** A publish of what is already live completes with `counts.unchanged = 1`, no event and no notification.
- **A batch reports closed forms** in `DraftBatchResult::$closed` (a fifth property) and does not filter them out silently. `DeployTemplateDrafts` reports a form of an archiving owner in `denied`, with the forms the gate refuses.
- **`DeployTemplateDrafts` is gated by `templates.publish` (Change) on the template**, which the body does not say. Without it an actor with no grant got every form id of the template back in `denied`. Each form is then asked for with `forms.deploy`, as the body says.
- **`DeleteForm`.** "Sent to ODK Central" is read as: the form has a build and its owner's project has a `central_project_id`. The submission count is read before the transaction; a 404 (the form was never created, or has only a draft and so no submissions feed) counts as none, so test submissions to a draft are not counted and are lost with the draft. The delete on ODK Central is registered with `afterCommit()`, so an outer transaction that rolls back sends nothing. A delete ODK Central refuses is logged as `form_left_on_central` with the ids and a redacted cause. The constructor gained a `Redactor`.
- **`Operations\Redactor` removes `/v1/test/<token>`** from anything it cleans. Not in the body; without it a draft address in an exception message would carry the token.
- **The restored mark after a late publish failure is conservative.** `RestoreConsumedStaleMark` puts the consumed mark back for any failed deploy or publish of a form, also when the draft had already been replaced. The form then reads as out of date and the next deploy reuses the build and clears it.
- **Central's warnings** are stored redacted and capped at 50 in `context.central_warnings`; a refused build's problems are capped at 200 in `context.problems`, with the full count in `counts.problems`.
- **`DraftCredential::serverUrl()`** is `{url}/v1/test/{token}/projects/{id}/forms/{xmlFormId}/draft`. The token is read in `Central\DraftDeployer`, `Central\DraftCredential` and `Actions\ReadDraftCredential`; `DraftTokenTest` also allows `Forms/FormState.php`, which reads only whether the key exists.
- **`FakeOdkCentral`.** `warnOnUpload()`, `rejectUpload()`, `draftOf()`, `versionsOf()`, `assignedAppUsers()` and `dieAfter()` are added as section 13.1 says. The OData feed no longer gives a next link for an empty page (`$top=0`). The fixtures of section 13.1 were recorded afterwards, with their cases in `FakeOdkCentralShapeTest` (see "As verified on ODK Central").
- **Tests.** `tests/Support/DeployHelpers.php`, `Tests\Support\InterruptedFormBuilder` and `Tests\Support\Central\WorkerKilled` are new. `Unit/Central/DeployTranslationsTest` holds every failure code and refusal to a sentence. `Unit/Actions/DeleteFormTest` is a new file. The scenario of section 13.4 is `Unit/Scenarios/DeployAndPublishScenarioTest`; its step 7 runs the import with the stand-in workbook checker, so "the import touched no owner's project" holds there by construction. In `Headless/NotificationPipelineTest` "rejects invalid authenticated actors before marking forms as processing" is replaced by the wrong-user-class cases of `DeployDraftTest` and `PublishFormTest`, and the export case is re-labelled for C10. `Unit/Services/OdkFormMediaServiceTest` lost its skipped draft-attachments case to `EndpointsTest`.
- **Reference app.** `App\Listeners\WriteTeamNameIntoClosingNote` is the `BuildingForm` listener (found by Laravel's listener discovery), `Tests\Support\FakedCentral` gained the form, draft, publish and assignment routes, and `tests/Feature/Deploy/DeployAndPublishTest.php` holds the cases of section 13.2 (20 tests, passing). The listener writes the team's name into the closing note of a form whose template has a question `end_note`, and does nothing for any other form.
- **Not built here:** the plan's proof with three queue workers in the reference app.

**As verified on ODK Central.** Run on 2026-12-22 against ODK Central v2026.3.1 (local, Docker) with `cd apps/reference && vendor/bin/pest --testsuite=Central`: 34 tests pass, 14 of them C6's. Every step goes through the package's actions on the synchronous queue: `ImportTemplate` (ODK Central checks the workbook), `CreateForm`, `DeployDraft`, `PublishForm`, `ReadDraftCredential`, the access actions and `DeleteForm`. Where this list and anything above or below differ, this list is what ODK Central does.

What passed, with no change to the package's `src/`:

- **A draft from a fresh install (runbook 3).** The deploy makes the team's project on demand, creates the form with `publish=false`, uploads the three files and reads back the schema and the draft token. The draft's version is the build's; ODK Central's MD5 of each file equals the build's; the stored schema equals `GET …/draft/fields?odata=false`.
- **An unchanged deploy sends no write.** It reads, finds the draft by its version and the files by their MD5, and completes with `counts.reused = 1`.
- **A changed form.** The draft is replaced (`POST …/draft`) and only the file whose bytes changed is uploaded: a draft that replaces another keeps the files of the one before under the same names.
- **Warnings.** Every form of the core template is answered with 400.16 for its regional language, on `POST …/forms` and on `POST …/forms/{id}/draft` alike. The warning is kept in `context.central_warnings` and the workbook is sent once more with `ignoreWarnings=true`: two uploads, never a third.
- **An interrupted deploy (F30, L64).** With the build put back to `built` and the draft pointer cleared, the next deploy adopts ODK Central's form and draft and sends no write.
- **Draft submissions (runbook 4).** Two submissions to `DraftCredential::serverUrl()` + `/submission` are accepted with 201 and listed by `GET …/draft/submissions`.
- **Publish (runbook 5).** `POST …/draft/publish?version=` and `POST …/draft` with no body both answer `{"success": true}`. After them the form has one version, the build's; a draft of the same version with the same files, which ODK Central copied itself; and a new draft token, which the package stores (a test submission at the new address is accepted). A form that was never deployed is published in one run.
- **Access (runbook 1, L91).** On forms published by `PublishForm`: the shared app user is assigned by the publish and lists the form with the build's version; an enumerator lists, downloads and submits its own form only; the checks of C5 hold unchanged.
- **Repeat publish (runbook 6, L58, M1).** A second publish sends no write and leaves the version list as it was. A changed form deployed and published makes a second version. `SetDataMapping` alone makes a new build with the same input hash and exactly one more version.
- **Deleting (runbook 25, P17).** With one submission on ODK Central, `GET …/forms/{id}.svc/Submissions?$top=0&$count=true` answers `@odata.count: 1` with an empty `value` and no next link, and the delete is refused with nothing removed. With none, the form is deleted here and then on ODK Central (`{"success": true}`). For a form that has only a draft the feed answers 404.1, so its test submissions do not block the delete.

What differed, and what was changed:

- **A form that has only a draft was taken as published.** ODK Central answers `GET …/forms/{id}` for such a form with the draft's `version` and `draftToken` (recorded in C5); only `publishedAt` says whether a version is live. `FormPublisher::isLive()` compared `version` alone, so a publish of a deployed draft found the build "live already" and published nothing, and the draft was never restored. `RemoteForm::publishedVersion()` (null while `publishedAt` is null) is now what `FormPublisher` and step 1 of `DraftDeployer` compare. This was the cause of the fifteen package tests that failed when C6 met the recorded fake.
- **A draft that replaces another keeps its draft token.** Section 6.2 says ODK Central issues a new token with a new draft. It does so only for the draft made after a publication. Nothing in `src/` relied on it (the token is read after every deploy and stored only when it differs); the fake now keeps the token on a replace, and the comment in `DraftDeployer` is corrected.
- **The answer to an attachment upload is the attachment**, not `{"success": true}`. `uploadDraftAttachment()` reads nothing from it. The fake follows.
- **An attachment's body.** `hash` is the MD5 of the bytes, as section 6.1 assumed. An attachment with no file has neither `updatedAt` nor `size`; one with a file has both. `RemoteAttachment` reads neither. The fake and `form-draft-attachments.json` follow.
- **A field's `binary` and `selectMultiple` are `true` or null**, never `false`. The schema is stored as given.
- **In the list of versions only the live one has an `enketoId`.** The fake follows.
- **The fake's 400.15 had a `result` key and an empty `warnings` list**; the recorded body has `details.error` and `warnings: null`. `rejectUpload()` follows.
- **The stand-in of the reference app** (`Tests\Support\FakedCentral`) answered a form that has only a draft with a null version. It now describes it as its draft.
- **`CentralExchanges` did not replace a draft token in an address** (`/v1/test/{token}/…`), in the list of requests or in a recorded answer. It does now.
- **The build writes a language as the installed language's name**, so ODK Central's warning names `French (Senegal) (fr-SN)` where the template's own check names `French - Senegal (fr-SN)`. Nothing was changed.

Fixtures recorded (section 13.1): `form.json`, `form-fields.json` and `form-draft-attachments.json` are now recorded; `form-draft.json`, `success.json` and `problem-400.16.json` say what C6 recorded again (a draft restored from the published version, the answers to `POST …/draft` and `POST …/draft/publish`, a warning on a draft upload). Still documented only: the body of an attachment linked to an entity list, the list of a project's forms, `problem-409.6`'s message, and `workflowWarnings`.

What still cannot be shown on a real ODK Central, and is proved against the fake only: a worker killed between two requests and every resumption that follows it except the one above, a write whose answer was lost, a 409.3 on `create()` after a lost answer, a 409.6 and `version_conflict`, a 400.15 on a team's form, an attachment the draft expects and the build lacks, and a delete ODK Central refuses after the local commit. Proved on two MySQL connections only: a deploy and a publish racing. Not tried: a closed form, `DeployOwnerDrafts` and `DeployTemplateDrafts` against the server, an enumerator named before the publish, and three queue workers.

Implementation design for [C6 of the Part C plan](2026-12-01-part-c-redesign.md#c6-build-deploy-and-publish). It turns "Build identity and history" and "Deploy and publish" in [section 6 of the target design](2026-11-27-target-design.md#6-central-builds-and-publishing), with point 5 of [section 5](2026-11-27-target-design.md#5-resolve-translate-and-validate) (owner data structures at build) and the pre-build hook of [section 3](2026-11-27-target-design.md#3-host-api-and-operations), into classes, signatures, rules and tests, on what [C2](2026-12-21-part-c-c2-implementation.md), [C3](2026-12-21-part-c-c3-implementation.md), [C4](2026-12-22-part-c-c4-implementation.md) and [C5](2026-12-22-part-c-c5-implementation.md) built. Acceptance is in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) (L01–L05, L28–L32, L34–L39, L52, L57, L58, L61, L64, L67, L68, L89–L91). The findings it closes are F7, F8, F10, F11 (the outgoing half), F12 (the upload half), F18, F21, F22, F26 (c), F27, F30, F38, P17 and P18 of the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md), and it gives P1 its final proof with a real publish (L91).

Out of scope: the translation file round trip (C7), entity lists and their delivery (C8: C6 only defines the boundary and refuses them clearly), pulls, closing a form, archiving and the scheduled work (C9), export (C10), any Filament UI and the rendering of a QR image (step 7b).

**No migration is needed.** [Section 15](#15-schema-fit) lists where a rule is carried by convention, and the one rule the schema cannot carry (an owner's own file).

Conventions:

- ODK Central's terms: project, form, form draft, draft token, version, form attachment, app user, assignment. "Build" is one `odk_form_builds` row: what a form was when it was sent. "Draft build" and "published build" are the rows `odk_forms.draft_build_id` and `published_build_id` point at. "Pending build" is the newest build of a form when it has no `deployed_at`.
- "Write" means any request to ODK Central that is not a `GET`. No write is ever repeated because it failed (C5 design 3.4): every step below reads Central first and writes only what is missing.
- Namespaces are under `Stats4sd\OdkLink\Core`. New code goes in `Forms\Build\` (a sub-folder of the `Forms\` folder approved in C4, not a new base folder), `Central\`, `Actions\`, `Jobs\`, `Events\`, `Listeners\`, `Contracts\` and `Exceptions\`.
- Nothing is kept for legacy compatibility. A deploy is never a side effect: only `DeployDraft`, `DeployOwnerDrafts`, `DeployTemplateDrafts` and `PublishForm` start one.
- C5 is being built while this is written. Where this document names something of C5 (`CentralClient`, `FormsEndpoint`, `ProjectProvisioner`, `FormAccess::sync()`, `CentralRequestFailed`, the fake's `loseAnswerOf()` and `duringNext()`), the C5 design is the reference.

## 1. Delivery

Two stacked PRs. They are clearly separable: the first makes and stores a build and never calls ODK Central; the second sends builds and uses nothing of the first that is not already shipped. Each keeps the three suites green on MySQL, PHPStan clean with empty baselines and Pint clean.

| PR | Branch | Stacked on | Contents |
| --- | --- | --- | --- |
| C6a | `part-c/c6a-builds` | `part-c/c5b-app-users` | `Forms\Build\` (`BuildInputs`, `BuildAttachment`, `AttachmentDelivery`, `AttachmentCollector`, `ManifestBuilder`, `XlsformWriter`, `ChoiceListCsvWriter`, `DefaultChoiceListCsv`, `OwnerDataStructures`, `BuildVersion`, `FormBuilder`, `BuildSnapshot`, `BuildFiles`, `BuildProgress`, `EntityListAttachments` with `UnavailableEntityListAttachments`), `Contracts\ChoiceListCsvProvider` with `ChoiceListCsvRequest` and `ChoiceListCsv`, `Events\BuildingForm`, `Exceptions\BuildRefused`, `MarkFormsStale::consume()` and `restore()`, the linking actions `SetAttachmentFile` and `SetAttachmentChoiceList`, `Forms\FormState` with `DraftState`, `LiveState`, `FormStatus` and `LastFailure`, `Exceptions\InvalidAttachmentUpload`, `Actions\ReadFormState`, `Actions\DownloadBuildFile`, config, the restored settings tests |
| C6b | `part-c/c6b-deploy-and-publish` | `part-c/c6a-builds` | The `FormsEndpoint` additions and `RemoteAttachment`, `Central\DraftDeployer`, `Central\FormPublisher`, `Central\DraftCredential`, `Jobs\DeployDraftJob`, `Jobs\PublishFormJob`, the actions `DeployDraft`, `DeployOwnerDrafts`, `DeployTemplateDrafts`, `PublishForm` and `ReadDraftCredential`, `Forms\Build\DraftBatch` with `DraftBatchResult`, `Events\FormDraftDeployed` and `FormPublished`, `Listeners\RestoreConsumedStaleMark` and `SendFormOperationCompletedNotification`, `Exceptions\DeployRefused` and `DeploymentFailed`, the Central step of `DeleteForm`, the `FakeOdkCentral` additions, the scenario, the real-Central steps, restored skips, ledger, roadmap, change log |

If review asks for one PR, the two merge without rework into `part-c/c6-builds-and-deploy`.

## 2. Abilities, operation types and locks

No new ability, no new `OperationType`, no new `LockKind` and no new `BuildStep`: `OperationType::Deploy` and `Publish`, `LockKind::FormBuild` and the seven steps of `Enums\BuildStep` were built in C2 for this.

| Ability | Access | Subject and owner | Actions |
| --- | --- | --- | --- |
| `forms.deploy` | Change | The `Form` | `DeployDraft` (through `Operations::start()`) |
| `forms.deploy` | Change | No subject, the owner named | `DeployOwnerDrafts`; each form is then authorised again by its own start |
| `forms.deploy` | Change | Each `Form` of the template | `DeployTemplateDrafts`: forms the actor may not deploy are reported, not thrown |
| `forms.publish` | Change | The `Form` | `PublishForm` (through `Operations::start()`). It needs no `forms.deploy`: refreshing the draft is part of publishing |
| `forms.deploy` | View | The `Form` | `DownloadBuildFile` (through `DownloadFile`), `ReadDraftCredential` |
| `forms.manage` | View | The `Form` | `ReadFormState` |
| `templates.manage` | Change | The `Template` of the attachment | `SetAttachmentFile`, `SetAttachmentChoiceList` |
| `forms.delete` | Change | The `Form` | `DeleteForm` (unchanged gate) |

- `Forms\Build\FormBuilder`, `Central\DraftDeployer`, `Central\FormPublisher`, `Forms\FormState` and `Forms\Build\DraftBatch` authorise nothing, like `FormCreator` and `ProjectProvisioner`: the actions and jobs above call them.
- `DeployDraft` and `PublishForm` make the check of the user's class that `ImportTemplate` makes before anything is started.
- A deploy and a publish of one form share the lock `form_build` from queueing to the closing update (L30). The lock is the unique key of `odk_operations`; nothing else is a lock. A pull (C9) and a translation import (C7) have their own.
- An owner's edit never reads or writes `odk_operations`, so it can neither extend nor release a deploy's lock (L57).
- Every guarded action has one `expectGuarded()` test.

## 3. Building (C6a)

### 3.1 The path from a form to a build

```php
namespace Stats4sd\OdkLink\Core\Forms\Build;

final class FormBuilder
{
    /**
     * Resolves, validates and records what the form is now. Must be called inside Operations::write().
     *
     * @throws BuildRefused when validation has a blocking problem; nothing is written
     */
    public function snapshot(Form $form, ?int $requestedBy): BuildSnapshot;
}

final readonly class BuildSnapshot
{
    public function __construct(
        public FormBuild $build,
        public bool $reused,             // an existing build has the same hashes
        public BuildInputs $inputs,
        public FormValidation $validation,
        public ?array $consumedStale,    // {since, reason} taken from the form, or null
    ) {}
}

final readonly class BuildInputs
{
    /** @param  list<BuildAttachment>  $attachments */
    public static function of(FormDefinition $definition, array $attachments): self;

    public array $manifest;      // section 3.6
    public array $mapping;       // section 3.7
    public string $inputHash;    // section 3.5
    public string $mappingHash;
    /** @var list<BuildAttachment> */
    public array $attachments;
}

final class XlsformWriter
{
    /** Writes the workbook of a manifest. A pure function of its arguments: no model, no query, no clock. */
    public function write(array $manifest, string $version, string $path): void;
}

final class BuildFiles
{
    /** Stores the workbook and each uploaded attachment as private media of the build. Stores nothing twice. */
    public function store(FormBuild $build, BuildInputs $inputs): void;

    /** A local copy of the stored workbook or attachment, for an upload. The caller removes it. */
    public function localCopy(FormBuild $build, ?string $attachment = null): string;
}
```

`FormBuilder::snapshot()` does, in this order, inside the caller's transaction:

1. `TemplateLock::shared($template)`, then the form row `FOR UPDATE`, read again. An import waits or is waited for; two snapshots of one form cannot interleave (the operation lock already forbids it; the row lock also serialises against an owner's edit, C4 design 3).
2. `FormResolver::resolve($form)`, then `OwnerDataStructures::ensure($form, $definition)` ([section 3.8](#38-the-owners-data-structures-a8-l90)). When that wrote anything, resolve once more, so the definition has no missing table or variable.
3. `FormValidator::validate()` on that definition. `AttachmentCollector::collect($definition)` adds its own problems ([section 4](#4-attachments-and-linking)). Any blocking problem: `BuildRefused` carrying the whole `FormValidation`. The transaction rolls back, so what step 2 wrote and the stale mark are as they were.
4. `BuildInputs::of()`: manifest, frozen mapping and the two hashes, all in memory.
5. **Reuse.** Among the draft build, the pending build and the published build, in that order, the first whose `(input_hash, mapping_hash)` equals the inputs' is the build. No other build is ever reused: an older version cannot be published again on Central.
6. **Otherwise insert** `odk_form_builds`: `number` = the form's highest + 1 (safe under the row lock), `central_version` from `BuildVersion::next()`, `template_revision_id`, `requested_by`, both hashes, `manifest`, `mapping`, `step = built`.
7. `MarkFormsStale::consume($form)`: reads `stale_since` and `stale_reason`, sets both to NULL and returns what it took ([section 7.3](#73-the-stale-mark-l31-l67)).

The snapshot reads no file and makes no request: a file's digests are read from its media row ([section 4.2](#42-linking-actions-c6a)) and a CSV is generated in memory. The private disk may be remote, and the design forbids a transaction across HTTP.

**Immutability.** `form_id`, `number`, `central_version`, `template_revision_id`, `input_hash`, `mapping_hash`, `manifest` and `mapping` are written by the insert of step 6 and never again; `Models\Concerns\ImmutableAttributes` throws `BuildIsImmutable` for anything else (built in C2). `schema`, `step`, `progress`, `deployed_at` and `published_at` are written only by `Forms\Build\BuildProgress`:

```php
final class BuildProgress
{
    /** One guarded UPDATE: moves `step` forward only, merges `progress` with JSON_MERGE_PATCH. */
    public function reach(FormBuild $build, BuildStep $step, array $progress = []): void;
    public function recordSchema(FormBuild $build, array $fields): void;      // WHERE schema IS NULL: written once
    public function recordDeployed(FormBuild $build): void;                   // deployed_at = COALESCE(deployed_at, now)
    public function recordPublished(FormBuild $build): void;                  // published_at = COALESCE(published_at, now)
}
```

`step` is the furthest step a build has reached, for people and for `FormState`. It is never what decides whether a remote write is sent: Central is read each time ([section 6](#6-central-additions-c6b)). `tests/Architecture/BuildWritesTest.php`: `odk_form_builds` is written only in `FormBuilder` and `BuildProgress`.

**Version.** `BuildVersion::next(int $number): string` is `"{YmdHis in UTC}.{number}"`, for example `20261222101502.7` (at most 25 of the column's 64 characters). The number makes it unique within the form; the time keeps it unique on Central when a form is deleted and made again with the same xmlFormId, which Central refuses to publish under a version it has already seen (409.6). The version is decided at the insert, before any request, and is excluded from the hash.

**Files.** After the transaction commits, `BuildFiles::store()` writes the workbook to a temporary file with `XlsformWriter` and stores it in the build's `workbook` collection as `{central_form_id}-{number}.xlsx`, then stores each uploaded attachment in `attachments` under its own name with the custom properties `sha256` and `md5`. A template file is copied from the template attachment's media and its SHA-256 is compared with the manifest's: a difference (the file was replaced between the snapshot and now) throws `BuildRefused` `build_inputs_changed`; the replacement has marked the form, so the next run makes a new build. A media item that is already stored with the right digest is left alone, so a run that reuses a build whose files were never stored (a crash after step 6) completes them: the same inputs give the same bytes.

### 3.2 The XLSForm workbook (L01–L05, L28, L29, F11)

`XlsformWriter` uses PhpSpreadsheet's `Spreadsheet` and `Xlsx` writer directly, as the workbook reader does (C3). It does not use Laravel Excel's export concerns: they follow the host's `config/excel.php` (value binder, temporary path, calculation), and the workbook must be the same on every host. Every cell is written with `setCellValueExplicit(…, DataType::TYPE_STRING)`, so `0`, `007`, a long number and a value that starts with `=` reach Central as authored. No style, no column width, no document property.

The writer reads the manifest only, never a model, so the stored workbook is exactly what the manifest says and can be written again from it.

| Sheet | Columns, in this order | Rules |
| --- | --- | --- |
| `survey` | `type`, `name`; then for each of `label`, `hint`, `guidance_hint`, `constraint_message`, `required_message`, `media::image`, `media::audio`, `media::video`, `media::big-image` that has a non-blank text in the form, one column per language of the form, `{field}::{language name} ({tag})`; then each of `relevant`, `constraint`, `calculation`, `required`, `read_only`, `default`, `repeat_count`, `appearance`, `parameters`, `choice_filter`, `trigger` that any row uses; then every extra column by its original header, in order of first appearance | One row per resolved row, in form order. `type` as authored (`select_one fruits`, `select_one_from_file villages.csv`). A closing row is `end group` or `end repeat` with a blank name: `__end:…` never leaves the platform. A text the form does not have is a blank cell, never another language's (L02). The module key is not written |
| `choices` | `list_name`, `name`; the text columns by the same rule; then the union of the lists' extra fields, in order of first appearance | Each list a `select_one`, `select_multiple` or `rank` row uses, once, in order of first use (L01). A list only a choice-list attachment uses is not here: it is a CSV. Choices in resolved order: the template's in template order without the owner's hidden ones, then the owner's (L03, L04, L05) |
| `settings` | `form_title`, `form_id`, `version`, `default_language`, `instance_name`, `allow_choice_duplicates`; then every other key of the template's settings, sorted by key | One row. `form_id` is `odk_forms.central_form_id`, never derived from the title (U28). `form_title` is the form's title. `version` is the build's `central_version`. `allow_choice_duplicates` is always `yes` (a cascade repeats names). `default_language` is `{name} ({tag})` of `FormDefinition::$defaultLanguage`, which is always a language of the form (L29). `instance_name` is written only when the resolver kept it (L28). A column with no value is left out |

- The row is the same on every call for one build, because it comes from the manifest and the stored version (L29).
- Two warnings are recorded on the operation (`context.warnings`) and logged once each with the form id: `default_language_unavailable` (the template's default is not a language of this form; the form's first language is written) and `instance_name_dropped` with the question names that are missing (`References::in()` of the template's expression, less the form's questions).
- Languages are written in the form's order. The header's language part and `default_language` are built by one method, so they cannot differ.

### 3.3 The `BuildingForm` hook (L52)

`Events\BuildingForm` (`formId`, `ownerId`, `templateId`, `operationId`) is dispatched with the event dispatcher by the job, synchronously, outside any transaction, after the form's modules are synced and before the snapshot. A host listener refreshes what it manages for that owner, typically with `ReplaceModule` or `ImportModuleReplacement` under `Actor::system('building form')`. Those actions take their own locks and mark the form; the snapshot that follows reads what they wrote and consumes the mark.

- The listener must not be queued: a queued listener has not run when the snapshot is taken. The README says so; the package cannot check it.
- A listener that throws fails the run with `building_form_hook_failed` (the exception is kept on the operation). Nothing has been sent to Central.
- The event is not dispatched by `ResolveFormDefinition` or `ValidateFormDefinition`: a preview never writes (design 1).
- A host whose data changes outside a deploy (a location list, a farm register) calls `MarkFormsStale::forOwner($ownerId, MarkFormsStale::HOST_DATA)` or `forForms()` itself, so `DeployOwnerDrafts` picks the forms up (design 6: "changes to host data or generated files must also mark affected forms"). `HOST_DATA = 'host_data'` and `ATTACHMENT = 'attachment'` are the two new reasons.

### 3.4 Choice-list CSVs and `ChoiceListCsvProvider`

```php
namespace Stats4sd\OdkLink\Core\Contracts;

interface ChoiceListCsvProvider
{
    /** The table for one choice-list attachment of one form. Null leaves it to the package. */
    public function csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv;
}

final readonly class ChoiceListCsvRequest
{
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $templateId,
        public string $attachmentName,
        public ResolvedList $list,                 // already without the owner's hidden choices, with its own
        /** @var list<ResolvedLanguage> */
        public array $languages,
        public ?ResolvedLanguage $defaultLanguage,
    ) {}
}

final readonly class ChoiceListCsv
{
    /** @param  list<string>  $headers  @param  list<list<string>>  $rows */
    public function __construct(public array $headers, public array $rows) {}
}
```

- Config `contracts.choice_list_csv`, resolved through `Support\ConfiguredContracts`; `null` (the default, and what a host's older published block gives) selects `Forms\Build\DefaultChoiceListCsv`.
- `DefaultChoiceListCsv`: headers `name`, `label` (the default language's label), `label_{tag}` for each language of the form, then the list's extra fields by their original headers. One row per resolved choice in resolved order. `filter_key` is internal and not written. So a hidden choice is absent from the CSV and an owner's choice is in it, by the same definition as the workbook (L05, design 5.2).
- The provider returns a table, not bytes. `ChoiceListCsvWriter::bytes(ChoiceListCsv): string` is the only serialiser: UTF-8 without a byte-order mark, `\n` line ends, a field quoted only when it needs it. So the same table always gives the same bytes and the same hash.
- A table with no `name` header, a blank or repeated header or a row of another width is the blocking problem `choice_list_csv_invalid` (the attachment's name in its parameters).
- The provider is called inside the snapshot transaction. It must not make a request to another server, and it must not write.

### 3.5 `input_hash` and `mapping_hash` (L67, L89, M1)

`input_hash` is the SHA-256 of `"odk-link-build/1\n"` followed by the canonical JSON (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, lists in their order, objects with keys sorted, by the recipe of `Imports\Template\Canonical`) of:

| Part | What goes in |
| --- | --- |
| `languages` | The form's languages in order, each as `[tag, name]` (the name is in the column headers) |
| `default_language` | Its tag |
| `settings` | The resolved settings (they carry the title and the form id), without `version` |
| `rows` | In form order, each as `[name or '' for a closing row, type, path, columns, extra, list name, attachment name, texts]`, texts as `field → tag → text` |
| `lists` | Each list the workbook or a CSV uses, in order of first use: `[list name, extra fields, choices]`, each choice as `[name, filter_key, extra, texts]` in resolved order |
| `attachments` | Sorted by name: `[name, delivery, sha256]`. The SHA-256 is of the bytes that will be sent: the stored file, or the generated CSV |

Left out on purpose: every database id, the template revision, the operation, the requester, the build number and version, every time, module keys and labels, `content_hash`, `managed_by`, whether a text is the template's or the owner's or stale, the list of hidden choices (a hidden choice is already absent), a data table's name, and the workbook file itself (its zip carries times). So:

- A save that changes nothing, an identical re-import, and an owner variant whose content equals the template's all give the same hash, and the deploy reuses the build (L67).
- A CSV whose bytes change (a host's data, a choice added) and a replaced file change it; a new day, a new revision number or a retry do not (L89).

`mapping_hash` is the SHA-256 of `"odk-link-mapping/1\n"` and the canonical JSON of the frozen mapping sorted by path, each as `[path, data_table_id, variables]`, variables sorted by name as `[name, variable_id, type, list name]`. A mapping-only change therefore gives the same `input_hash`, another `mapping_hash`, a new build, a new version string and, on the next explicit publish, a new version on Central whose workbook differs only in `version` (M1).

### 3.6 The manifest (L90)

`ManifestBuilder::build(FormDefinition, list<BuildAttachment>): array`. `"manifest": 1` is its shape version. Everything order-bearing is a list.

| Key | Content |
| --- | --- |
| `form` | `id`, `owner_id`, `template_id`, `template_revision_id`, `central_form_id`, `title` |
| `languages`, `default_language` | `[{id, tag, name}]` in order; the default's tag |
| `settings` | As resolved, without `version` |
| `modules` | `[{module_id, key, label, variant_id, source, managed_by, content_hash}]` in form order |
| `rows` | `[{id, module_key, name, type, base_type, closing, path, columns, extra, list, attachment, texts}]`: what C9 needs to turn a submission of this version into records and what C10 needs for headings |
| `choice_lists` | `[{id, list_name, owner, extra_fields, choices: [{id, name, filter_key, origin, extra, texts}], hidden: [{id, name, filter_key}]}]`: the codes, labels, filters, the owner's additions and the exclusions of this version |
| `attachments` | `[{name, source, delivery, sha256, md5, bytes, list}]` |
| `warnings` | The warning codes of the validation, for the record |

The frozen mapping is the separate column `mapping` (C2 design 2): `[{path, data_table_id, data_table_name, owner_repeat, variables: [{name, variable_id, type, list_name}]}]`, root first. A submission is always projected with the mapping of its own build, late arrivals and corrections included (M1); saving a mapping or publishing never moves a record. C9 reads it; C6 only writes it.

`FormDefinition::toArray()` is still not built (C4 as built): the manifest is its only serialised form and `ManifestBuilder` is its only writer.

### 3.7 Reuse, and what a build is never

- An unchanged form builds nothing new: the snapshot finds the draft build by its hashes and returns it with `reused = true`.
- A form put back to what is live (an edit, a deploy, the edit undone) finds the published build. The deploy then restores Central's draft from the published version and moves the draft pointer back ([section 6.2](#62-centraldraftdeployer)), and a publish has nothing to do. So "the live form differs from the draft" is exactly "the two pointers differ" (L39).
- A pending build that a later snapshot does not match is left as history: never deployed, never deleted while its form exists (`immutable_history`, C2).
- A build is never edited to carry a new version, and a workbook is never regenerated from live rows.

### 3.8 The owner's data structures (A8, L90)

`Forms\Build\OwnerDataStructures::ensure(Form $form, FormDefinition $definition): bool` writes what `FormDefinition::$mappings` describes as missing and says whether it wrote.

| Described by the resolver | Written |
| --- | --- |
| A path with no table whose repeat is the owner's own (`ownerRepeat`) | A data table of the owner, named `{root table's name}_{repeat name}` with a numeric suffix when taken among the owner's tables (the rule of `DefaultDataStructures`), labelled with the repeat's default-language label; and the owner's mapping for the path (`owner_id` set, `is_override = false`) |
| A variable with no id for an owner's question (`shared = false`) | An owner variable in the table the question lands in: name, default-language label, type, the next position, its list |
| A variable with no id for a template question (`shared = true`): a table the template was pointed at with `SetDataMapping`, which leaves variables to the build | A shared variable (`owner_id` NULL) in that table |
| A retired variable of the same name and type | Revived (`retired_at` = NULL), never duplicated |

- A path with no table that is the template's own, a table private to another owner and a variable of another type are blocking problems of the validator (`mapping_missing`, `mapping_table_not_permitted`, `variable_type_conflict`): nothing is created for them.
- Inserts are `insertOrIgnore` on the unique keys `(owner_key, name)`, `(template_id, owner_key, path)` and `(data_table_id, owner_key, name)`, then read again, so two forms of one template that build at once converge on one shared variable.
- Nothing is ever removed or retired here: a question an owner deleted leaves its variable, which historical records still use (D22).
- It marks no form: it changes nothing a workbook is built from, and the mapping hash is computed after it.

### 3.9 `DownloadBuildFile`

`Actions\DownloadBuildFile::handle(Actor $by, FormBuild $build, ?string $attachment = null): StreamedResponse` finds the build's workbook media, or the media named `$attachment` in its `attachments` collection, and hands it to `DownloadFile::handle()`, which already authorises `forms.deploy` with View on the build's form and serves the `FormBuild` collections (C2 design 4.6). A build whose file is not stored yet, or a name the build does not have, is the `ModelNotFoundException` of `DownloadFile`. The file is the exact one sent to Central.

## 4. Attachments and linking

### 4.1 What a build carries (L68, F26)

`AttachmentCollector::collect(FormDefinition): array{0: list<BuildAttachment>, 1: list<DefinitionProblem>}` turns `FormDefinition::$attachments` (only names a row or a media text of **this** form refers to, an owner's own modules included) into what is sent:

| Source of the definition | `BuildAttachment` | When it cannot be supplied |
| --- | --- | --- |
| `file` with a stored file | `delivery = upload`, `sha256`, `md5` and `bytes` read from the media row's custom properties, `mediaId` | No stored file is the validator's `attachment_missing` (C4), unchanged |
| `choice_list` | `delivery = upload`, the CSV of [section 3.4](#34-choice-list-csvs-and-choicelistcsvprovider) generated now, its digests, `contents` held in memory | `attachment_missing` when the list is gone; `choice_list_csv_invalid` for a bad table |
| `entity_list` | Whatever `Forms\Build\EntityListAttachments::attachmentFor(FormDefinition, ResolvedAttachment): ?BuildAttachment` returns | In C6 the interface is bound to `UnavailableEntityListAttachments`, which returns null: the blocking problem `attachment_source_unavailable` |

- `Forms\Build\AttachmentDelivery` is `Upload` (bytes are sent to the draft) or `CentralList` (the draft's attachment is linked to an entity list on Central). C6 produces and deploys `Upload` only.
- A module left out of a form takes its files with it: the collector never sees them, so nothing is uploaded that Central does not expect (F26 c).
- Two new `ProblemCode` cases, both blocking, with their sentences under `forms.problems`, rows in section 8 of the C4 design and tests: `AttachmentSourceUnavailable` and `ChoiceListCsvInvalid`.

**What waits for C8.** The real `EntityListAttachments` (a shared list as an owner-filtered CSV with `delivery = upload`, an owner's list as `central_list`), the action that links a definition to an entity list, and the link step of the deployer (`PATCH …/draft/attachments/{name}` with `{"dataset": true}`, recorded in `progress.linked_lists`), which goes at the marked place in [section 6.2](#62-centraldraftdeployer). Until then a form that refers to an entity-list attachment cannot be built and says why.

### 4.2 Linking actions (C6a)

The C3 design left linking to C6. A definition is made by the import as `source = file` with no stored file ("unlinked").

| Action | Signature | Rules |
| --- | --- | --- |
| `SetAttachmentFile` | `handle(Actor $by, TemplateAttachment $attachment, string $path, string $originalName): TemplateAttachment` | A readable file of at most `attachments.max_file_kilobytes` (default 10240, read with its default); otherwise `Exceptions\InvalidAttachmentUpload` (`too_large`, `unreadable`), the sibling of `InvalidWorkbookUpload`. The SHA-256 and MD5 are computed from the given file. Same source and same SHA-256 as stored: nothing written, nothing marked. Otherwise the file is stored outside any transaction in the `file` collection under the attachment's own name with the custom properties `sha256`, `md5` and `bytes` (`$originalName` is untrusted and kept only as a cleaned custom property), then one transaction under `TemplateLock::exclusive()` sets `source = file`, clears `choice_list_id` and `entity_list_name`, and calls `MarkFormsStale::forTemplate($template, MarkFormsStale::ATTACHMENT)` |
| `SetAttachmentChoiceList` | `handle(Actor $by, TemplateAttachment $attachment, ChoiceList $list): TemplateAttachment` | The list is a live list of the same template with no owner (`OwnerMismatch` otherwise). Sets `source = choice_list` and `choice_list_id`, removes a stored file after commit, marks the template's forms. The same list again: nothing written |

Every form of the template is marked, not only the forms that use the attachment: finding those means resolving each form. A form that does not use it builds the same hashes, reuses its build and loses the mark at its next deploy.

## 5. `FormState` (L32, L39, F7, F10, F22)

`Forms\FormState::of(Form $form): self` and `FormState::forForms(iterable $forms): array<int, self>` (the same number of queries for one form or a page of them). It reads `odk_forms`, the two pointed builds through `FormBuild::withoutPayload()` and `odk_operations`. It never calls ODK Central and never writes. `Actions\ReadFormState::handle(Actor $by, Form $form): FormState` is the guarded entry.

Nothing is stored that could disagree with these columns: there is no `draft_needs_update`, `live_needs_update` or `processing` flag.

| Property | Derived from |
| --- | --- |
| `DraftState $draft` | `None`: `draft_build_id` is NULL. `OutOfDate`: a draft build and `stale_since` set. `Current`: a draft build and no mark |
| `LiveState $live` | `NotPublished`: `published_build_id` is NULL. `Current`: published, the two pointers are equal and there is no mark. `Behind`: published, and the pointers differ or the form is marked |
| `bool $closed` | `closed_at` is set (written by C9) |
| `FormStatus status()` | The one word for a list: `Closed`, else `NeverDeployed` (`draft = None`), `DraftOutOfDate`, `Published` (`live = Current`), else `DraftReady` (a current draft that is not, or not yet, what is live) |
| `?Operation $current` | `Operations::active($form, LockKind::FormBuild)`: its type, status (`queued` or `running`) and step |
| `?LastFailure $lastFailure` | The newest finished `deploy` or `publish` run of the form when it failed, as `Forms\LastFailure` (`operationId`, `type`, `code`, `message()` from `OperationFailure::messageFor()`, `at`). Null once a later run succeeded |
| `?CarbonImmutable $staleSince`, `?string $staleReason` | The columns |
| `?int $draftBuildId`, `?int $draftNumber`, `?CarbonImmutable $snapshotAt`, `?CarbonImmutable $deployedAt` | The draft build: `id`, `number`, `created_at` (the snapshot time, which a publish and a restored draft never change) and `deployed_at` |
| `?int $publishedBuildId`, `?string $publishedVersion`, `?CarbonImmutable $publishedAt` | The published build |
| `bool $unfinishedPublish` | The published build's `step` is before `draft_restored`: access or the draft still has to be completed by another publish |
| `canTestDraft(): bool` | `draft = Current`, not closed, and the draft build's `progress` holds a draft token |
| `needsDeploy(): bool`, `needsPublish(): bool` | `draft` is not `Current`; `draft = Current` and `live` is not `Current` |

A draft deploy can never make the form read "published", and a publish leaves `live = Current` until the next change, because both are pointer comparisons and not toggles (F10, L39).

## 6. Central additions (C6b)

### 6.1 `FormsEndpoint` and `RemoteAttachment`

C5 ships `find()`, `draft()`, `create()`, `replaceDraft()` and `delete()`. C6 adds:

| Method | Central route | Notes |
| --- | --- | --- |
| `restoreDraft(int $project, string $xmlFormId): void` | `POST …/forms/{id}/draft` with no body | Central copies the published version, its attachments included, into a new draft |
| `publish(int $project, string $xmlFormId, string $version): void` | `POST …/forms/{id}/draft/publish?version=` | Always with the explicit version |
| `draftFields(int $project, string $xmlFormId): array` | `GET …/forms/{id}/draft/fields?odata=false` | The schema stored on the build |
| `draftAttachments(int $project, string $xmlFormId): list<RemoteAttachment>` | `GET …/forms/{id}/draft/attachments` | |
| `uploadDraftAttachment(int $project, string $xmlFormId, string $name, string $path, string $contentType): void` | `POST …/forms/{id}/draft/attachments/{name}` | Through `CentralClient::upload()` |
| `submissionCount(int $project, string $xmlFormId): ?int` | `GET …/forms/{id}.svc/Submissions?$top=0&$count=true` | `@odata.count`; null for 404. Used by `DeleteForm` only |

`Central\RemoteAttachment` (`final readonly`, `fromResponse()`): `name`, `type`, `exists`, `blobExists`, `datasetExists`, `hash` (Central's MD5 of the stored file).

Nothing in C6 relies on what `create()` and `replaceDraft()` return: the deployer reads the draft afterwards. (Central answers `{"success": true}` to a draft upload, which is not a form body, so `replaceDraft()` returns nothing, whatever the table in section 3.1 of the C5 design says.)

### 6.2 `Central\DraftDeployer`

`deploy(FormBuild $build, OperationHandle $handle): void`. No authorisation. Never inside a transaction. It makes Central's draft be this build, and every part of it reads before it writes, so running it again after any failure is the resumption. The workbook's `version` cell is the build's `central_version`, which is how a draft is recognised as this build's.

| # | Checkpoint | Reads | Writes only when | Recorded |
| --- | --- | --- | --- | --- |
| 1 | `uploading` | `find()` and `draft()` | **No form**: `create(…, ignoreWarnings: false)`. **A draft whose `version` is the build's**: nothing. **No such draft and the form's published version is the build's**: `restoreDraft()`. **Otherwise**: `replaceDraft(…, ignoreWarnings: false)` | `BuildProgress::reach($build, Uploaded, ['uploaded_at' => …])` |
| 2 | `attachments` (counts `attachments_total`, `attachments_sent`) | `draftAttachments()` | For each `upload` attachment of the manifest that Central expects: nothing when `blobExists` and `hash` equals the manifest's `md5`; otherwise `uploadDraftAttachment()` from `BuildFiles::localCopy()`. A checkpoint before each upload | `progress.attachments.{name} = {md5, at}` after each one; then `AttachmentsDone` |
| 2b | — | — | C8: link each `central_list` attachment | `progress.linked_lists` |
| 3 | `reading_schema` | `draftAttachments()` again, `draftFields()`, `draft()` | — | `recordSchema()`, `progress.draft_token` (encrypted with `Crypt::encryptString()`), then `SchemaRead` |

Rules:

- **Warnings (`ignoreWarnings`).** The first upload is sent with `ignoreWarnings=false`. A 400.16 means Central stored nothing: its warnings are kept on the operation (`context.central_warnings`, redacted) and the same upload is sent once with `ignoreWarnings=true`. That is not a blind retry: the first answer is a refusal, not a lost answer. Warnings are therefore shown and never silently dropped, and they do not stop a team (F12: missing labels are stopped by the platform's own validation, not by Central).
- **A rejected workbook.** 400.15 fails the run with `form_rejected_by_central`, Central's message kept as `central` and shown on the operation. Local validation has already named a missing label's list, choices and languages before anything was sent (L36, L81), so this is what remains.
- **A lost answer.** `create()` or `replaceDraft()` that comes back `outcomeUnknown` is followed by one `draft()` in the same call; a draft with the build's version is adopted, otherwise the exception is rethrown. A 409.3 on `create()` (the form appeared since the read, or a previous run's answer was lost) is followed by one `find()` and the replace path. A second `POST …/forms` is never sent for one build in one call (L64, F30).
- **Attachments Central does not expect** (a name the form's XML does not ask for) are not sent; their names go to `progress.skipped_attachments` and one log line. **Attachments Central expects and the build does not have** (step 3's second list still shows `exists = false`) fail the run with `attachment_not_supplied` and the names: a draft that cannot load its file must not be called deployed.
- A draft replaced on Central keeps the files of the previous draft under the same names. The MD5 comparison is what sends a changed CSV again and skips an unchanged logo.
- The draft token is read last, because Central issues a new one with a new draft.

### 6.3 `Central\FormPublisher`

`publish(FormBuild $build): void` makes the build's version the live one, once.

1. `find()`. The form's published `version` is the build's: nothing to send (a repeat, or a previous run whose answer or local write was lost).
2. Otherwise `publish($project, $xmlFormId, $build->central_version)`.
3. `outcomeUnknown`: one `find()`; the build's version live means it happened, otherwise rethrow.
4. 409.6 (Central has had this version): one `find()`; the build's version live means it was this build, otherwise `DeploymentFailed` `version_conflict`.

`isLive(FormBuild $build): bool` is step 1 alone.

### 6.4 `Central\DraftCredential`

`Actions\ReadDraftCredential::handle(Actor $by, Form $form): DraftCredential` is the only way a draft token leaves a build. Refused with `DeployRefused` `draft_not_current` unless `FormState::canTestDraft()`. `DraftCredential` (`final readonly`, not `JsonSerializable`, no `__toString()`): `serverUrl()` is `{url}/v1/test/{token}/projects/{central_project_id}/forms/{central_form_id}/draft`, `collectSettings()` and `qrPayload()` as `AppUserCredential` (C5 design 6.3). `tests/Architecture/DraftTokenTest.php`: `draft_token` is read only in `Central\` and this action. Rendering is the UI's (L59, step 7b).

## 7. `DeployDraft` (C6b)

### 7.1 The action

`Actions\DeployDraft::handle(Actor $by, Form $form): Operation`.

1. The user's class, then `CentralConnection::required()` (`MissingPrecondition`, no request).
2. `Operations::start(OperationType::Deploy, $form, $by, job: fn (Operation $o) => new DeployDraftJob(…))`. That authorises `forms.deploy` on the form (and so refuses an inactive owner), refuses while the owner is being archived, and takes the lock: a second start, a double click or a publish in progress is `OperationAlreadyRunning` (L30, F8). The `$within` closure reads the form again and throws `DeployRefused` `form_closed` when `closed_at` is set.
3. The job is dispatched after commit. A dispatch that fails leaves the run failed and unlocked (C2).

Nothing is resolved, validated or sent in the request. `ValidateFormDefinition` is what a screen calls to show problems before the button is pressed.

### 7.2 `Jobs\DeployDraftJob`

`extends OperationJob`. It carries ids. A retry is a new operation; what it finds in `odk_form_builds` and on Central is what makes it resume.

| # | Checkpoint | Work | Transaction |
| --- | --- | --- | --- |
| 1 | `preparing` | `ProjectProvisioner::ensure($owner)` (C5): the owner's project exists on Central | None |
| 2 | `preparing` | `Operations::write()`: `TemplateLock::shared()`, then `FormModuleSynchroniser::sync($template, [$form])`, so the form has every module the template gained, also for an owner that was inactive at the import (L61, F27) | One, short |
| 3 | `preparing` | `BuildingForm` ([section 3.3](#33-the-buildingform-hook-l52)) | None |
| 4 | `building` | `Operations::write()`: `FormBuilder::snapshot()`, then `Operations::checkpoint()` with `context` `build_id`, `build_number`, `reused`, `consumed_stale` and `warnings`. `BuildRefused` is caught after the rollback: the problems go to `context.problems` (code and parameters, at most 200) and the run fails with `form_invalid` | One |
| 5 | `storing_files` | `BuildFiles::store()` | None |
| 6 | `uploading`, `attachments`, `reading_schema` | `DraftDeployer::deploy()` | None; each record is one guarded statement |
| 7 | `recording` | `Operations::write()`: `BuildProgress::recordDeployed()`, `UPDATE odk_forms SET draft_build_id = ?`, then `Operations::complete($handle, new FormDraftDeployed(…), $counts)` | One |

- **The pointer moves last** (design 6.3). Until step 7 commits, `FormState` shows the previous draft and the running or failed operation.
- **An unchanged form**: step 4 reuses the draft build, step 5 stores nothing, step 6 reads Central and writes nothing there, step 7 changes nothing and completes with `counts.reused = 1` and `FormDraftDeployed::$changed = false`.
- **An edit while the job runs** (L31, L57): the workbook comes from the manifest, so the edit is not in this draft; the edit's own transaction marks the form after step 4 consumed the earlier mark, and nothing later clears it. The form reads `DraftOutOfDate` when the deploy finishes.
- **Two generated files never race** (L37): every file belongs to one build, temporary files are per process, and one form has one run.
- **A killed worker**: the queue calls `failed()`, the run is closed, the mark is restored ([section 7.3](#73-the-stale-mark-l31-l67)), and the next `DeployDraft` matches the pending build by its hashes and goes on from what Central has. The first failure stays on the first operation; the second run does not fail with "already exists" (L64).
- **An owner that is gone or inactive** (L38): `OperationJob` fails the run with `owner_inactive` before `run()`. One log line, one notification per cause, nothing sent.
- Counts: `attachments_total`, `attachments_sent`, `attachments_skipped`, `problems`, `warnings`, `reused`.

### 7.3 The stale mark (L31, L67)

`MarkFormsStale` stays the only writer of `stale_since` and `stale_reason`. Two methods are added:

- `consume(Form $form): ?array{since: string, reason: string}` sets both to NULL and returns what was there. It is called once, as the last statement of `FormBuilder::snapshot()`, in the transaction that inserts or selects the build. Before that commit nothing is consumed: a refused build rolls it back.
- `restore(int $formId, string $since, string $reason): void` is one statement that puts the consumed mark back: `stale_reason` and `stale_since` take the consumed values where `stale_since IS NULL OR stale_since > ?`. A form marked again since the snapshot gets its earlier time back, so the earliest unbuilt change still wins.

`Listeners\RestoreConsumedStaleMark` listens to `Events\OperationFailed`. For a `deploy` or `publish` run whose `context.consumed_stale` is set, it calls `restore()`. `OperationFailed` is dispatched by every way a run can fail (a thrown exception, a killed worker, the timeout sweeper, a takeover), so no failure path has to remember it. It is registered before the notification listener, never throws, and is idempotent.

Nothing is done on success: the mark is already gone, and a mark made after the snapshot belongs to a change this build does not contain.

A form with no mark is still deployed when asked: the snapshot compares hashes whatever the mark says. The mark only chooses what `DeployOwnerDrafts` offers and what a screen shows.

## 8. `DeployOwnerDrafts` and `DeployTemplateDrafts` (L33)

```php
// Actions
DeployOwnerDrafts::handle(Actor $by, Model&FormOwner $owner, bool $onlyChanged = true): DraftBatchResult
DeployTemplateDrafts::handle(Actor $by, Template $template, bool $onlyChanged = true): DraftBatchResult

// Forms\Build
final readonly class DraftBatchResult
{
    /** @param list<Operation> $started  @param list<int> $busy  @param list<int> $denied  @param list<int> $closed */
    public function __construct(public string $batch, public array $started, public array $busy, public array $denied, public array $closed) {}
}
```

- **Many operations, not one.** Each form has its own build lock and its own outcome, and the design sends every form "through the same action". `Forms\Build\DraftBatch::start()` calls the body of `DeployDraft` once per form, so each form gets its own `deploy` operation, its own job and its own `FormDraftDeployed`. There is no parent operation and no batch lock: nothing needs excluding across forms. Every operation of one call carries `context.batch` (a UUID) so a screen can show them together.
- **Which forms.** The owner's forms (or the template's), not closed, and with `$onlyChanged` only those with `stale_since` set or no draft build. An unmarked form is skipped without resolving it.
- **Per form**: `OperationAlreadyRunning` puts the form in `busy` and the batch goes on; `AccessDenied` puts it in `denied` (`DeployTemplateDrafts` only: `DeployOwnerDrafts` has already authorised the owner and lets a per-form refusal throw); `DeployRefused` `form_closed` puts it in `closed`.
- Each start is its own transaction with its own after-commit dispatch. A failure half-way leaves the earlier forms queued and is reported; nothing needs undoing.
- The action makes no request to Central. The jobs of one owner serialise their first `ProjectProvisioner::ensure()` on the provisioning lock (C5) and converge on one project.
- An ODK Central outage fails each job with a `global` cause, so the batch notifies once (C5 design 3.3).
- Opening a page never calls either action (L33 is step 7b's row; the core gives it nothing to call by accident).

## 9. `PublishForm` (C6b)

`Actions\PublishForm::handle(Actor $by, Form $form): Operation` is `DeployDraft::handle()` with `OperationType::Publish` (ability `forms.publish`) and `Jobs\PublishFormJob`. The lock is the same one and is held from queueing until the draft is restored (L30, L35).

| # | Checkpoint | Work |
| --- | --- | --- |
| 1–5 | `preparing`, `building`, `storing_files` | Steps 1 to 5 of the deploy job: project, module sync, `BuildingForm`, snapshot, files. A changed form gets a new build; a current draft is found by its hashes and nothing is rebuilt (L58) |
| 6 | `publishing` | `FormPublisher::isLive($build)`. **Not live**: `DraftDeployer::deploy()` (which sends nothing when Central already has this draft), then one `Operations::write()` that sets `draft_build_id` and `deployed_at`, then `FormPublisher::publish()`. **Live already**: neither |
| 7 | `publishing` | `Operations::write()`: `BuildProgress::recordPublished()` and `reach(Published)`, `UPDATE odk_forms SET published_build_id = ?`. The live build is recorded as soon as it is live, so a pull matches its version even if the next steps fail |
| 8 | `granting_access` | `FormAccess::sync($form)` (C5): the form-level `app-user` assignment for the owner's shared app user and for each enumerator app user named for this form, and removal of the ones no longer wanted. Then `reach(AccessGranted, ['access' => …])` |
| 9 | `restoring_draft` | `draft()`: a draft with the build's version is there, nothing; otherwise `restoreDraft()`. Then steps 2 and 3 of the deployer (attachments Central did not carry over, schema unchanged, the new draft token). Then `reach(DraftRestored)` |
| 10 | `recording` | `Operations::write()`: `complete($handle, $event)`. The event is `FormPublished` when this run moved the build to `draft_restored`; null when it was already there |

- **A repeat publish** (L58, F38, P18): the snapshot returns the published build, step 6 finds it live, steps 7 to 9 change nothing locally or on Central, and the run completes with `counts.unchanged = 1` and no event. No version is made on Central, no row is added, devices download nothing.
- **Never an unchanged build twice.** `central_version` is unique per form, the publish names it, and step 1 of the publisher looks before it sends.
- **A mapping-only change** (M1): the snapshot's `mapping_hash` differs, so there is a new build and a new version, published here and only here.
- **Killed after publication, before the local write**: the next `PublishForm` builds the same hashes, finds the version live in step 6 and records it in step 7. One live version.
- **Killed after step 7**: `FormState::$unfinishedPublish` is true and the failure is shown. The next `PublishForm` finds nothing to publish and finishes access and the draft, then emits `FormPublished`: once, by the run that completes the pipeline.
- **The restored draft** is Central's copy of the published version, so it is "the same files". The build's `created_at` (the snapshot time) and `deployed_at` are not touched. The form reads `draft = Current`, `live = Current`.
- **Publication never announces a draft, and a draft never announces publication** (L39): a publish run emits `FormPublished` only, with `draftRefreshed` true when it had to send the draft.
- **A failed publish releases the lock** like every failed run, and restores the consumed mark (L35).
- A template's check form lives in the platform project under the template's own operation (C5); nothing here reads or writes it, and nothing there can replace a team's draft (L35).

### `DeleteForm` on Central (P17)

`DeleteForm` keeps its signature and gains two steps. A form with no build has never been sent: neither step runs for it.

1. **Before the transaction**, one read: `FormsEndpoint::submissionCount()` for the owner's project and the form's xmlFormId. A count above zero is the new blocker `submissions_on_central` (`DeletionRefused`, nothing removed): submissions that have not been pulled yet are as real as stored ones, and until C9 pulls them the local count says nothing. A failed read lets `CentralRequestFailed` out: nothing is deleted while Central cannot be asked.
2. The local checks and the local delete, in the transaction that exists.
3. **After that transaction has committed**, `FormsEndpoint::delete()` (404 is done). Never before: P17 was a form deleted on Central whose local delete then failed.

A Central delete that fails after the local commit leaves a form on Central that the platform no longer has. It is logged as an error with the project and form ids (`form_left_on_central`) and `DeleteForm` still returns the impact: the local deletion is a fact. If the owner is given the template again, the new form has the same xmlFormId and the deployer adopts what is there ([section 6.2](#62-centraldraftdeployer)). The docblock of `DeleteForm` ("before the local delete") is corrected.

## 10. Events, notifications and failure codes

| Event | Dispatched | Payload |
| --- | --- | --- |
| `Events\BuildingForm` | Synchronously, before the snapshot | `formId`, `ownerId`, `templateId`, `operationId` |
| `Events\FormDraftDeployed` | After the commit of the deploy's last write, by `Operations::complete()` (L34). Never by a publish, never by a failed or superseded run | `formId`, `ownerId`, `buildId`, `buildNumber`, `operationId`, `requestedBy`, `changed`, `warnings` |
| `Events\FormPublished` | After the commit of the publish run that completes the pipeline | `formId`, `ownerId`, `buildId`, `centralVersion`, `previousBuildId`, `operationId`, `requestedBy`, `draftRefreshed` |

Both outcome events are `final readonly` and `ShouldDispatchAfterCommit`, like `TemplateImportCompleted`. `Listeners\SendFormOperationCompletedNotification` tells the requester (not the administrators) that a draft is ready to test or that a form is published, as `SendTemplateImportCompletedNotification` does for an import: one notification, not kept, never throwing. Failures use the pipeline of C2 unchanged: the requester first, else the administrators, one per cause.

Failure codes. The sentence is `odk-link::operations.failures.{code}` in `resources/lang/en/operations.php`; `OperationFailure::fromThrowable()` gains arms for `BuildRefused` (its reason) and `DeploymentFailed` (its code, parameters and `central`).

| Code | When | `global` | Sentence (final wording at implementation) |
| --- | --- | --- | --- |
| `form_invalid` | Blocking problems at the snapshot; `context.problems` holds them | No | "The form has :count problem(s) that must be fixed before it can be sent to ODK Central." |
| `build_inputs_changed` | A file changed between the snapshot and storing it | No | "A file of this form changed while it was being built. Try again." |
| `building_form_hook_failed` | A `BuildingForm` listener threw | No | "The platform could not prepare this form's content. An administrator has the details." |
| `form_rejected_by_central` | 400.15 on the workbook | No | "ODK Central could not read the form. The details have been recorded." |
| `attachment_not_supplied` | Central expects a file the build does not have | No | "ODK Central expects :count file(s) this form does not supply: :names." |
| `version_conflict` | 409.6 and the live version is not this build's | No | "ODK Central already has another form published under this version." |
| `form_closed` | The form was closed between the start and the job | No | "This form is closed, so it was not sent." |
| C5's `central_*`, `project_missing_on_central`, `project_archived`, `provisioning_busy` | From `ProjectProvisioner`, the client and `FormAccess` | As C5 | As C5 |

`Exceptions\DeployRefused` (`reason()`, sentence under `odk-link::forms.refusals.{reason}`) carries what a user can cause synchronously: `form_closed`, `draft_not_current`. A translations test holds codes, reasons and sentences together, as `IssueTranslationsTest` does.

## 11. Concurrency and resumability, in one place

| Event | State left | What the next run does |
| --- | --- | --- |
| Two starts for one form, or a deploy and a publish | One operation; the other caller gets `OperationAlreadyRunning` | — |
| Validation refuses | Nothing written, mark untouched, run failed `form_invalid` | A new run after the fix |
| Crash after the build row, before its files | Pending build without media; mark restored | Same hashes: reuses the build, stores the files |
| Crash after `POST …/forms` or `POST …/draft` | A draft on Central with the build's version; `step` may still say `built` | Reads the draft, recognises the version, sends no workbook |
| Answer to the upload lost | The same | One read in the same call; else as above |
| Crash between two attachments | Some files on the draft | Compares MD5s, sends the rest |
| Edit during the upload | The form marked after the snapshot | This run finishes with the snapshot; the form reads out of date |
| A file or a mapping changed, then deploy | New hash | New build, new version; the old pending build stays as history |
| Crash after `POST …/draft/publish` | Live on Central, `published_build_id` not set | Finds the version live, records it, goes on to access |
| Crash after access, before the draft | No draft on Central; `step = access_granted` | `restoreDraft()`, token, `FormPublished` |
| Publish pressed again | Nothing | Reads only: no write, no version, no event |
| Worker killed by the queue | Run closed by `failed()`, mark restored by the listener | As the matching row above |
| Run abandoned without `failed()` | Closed by the sweeper as `timed_out`, mark restored | The same |
| Central down | Run failed with a `global` cause before or between steps | A new run resumes |

No step holds a transaction across a request, and no step depends on a previous run having finished.

## 12. Config, host checks and housekeeping

```php
'contracts' => [
    // …
    // Supplies the rows of a choice-list CSV for one form. Null uses the package's own.
    'choice_list_csv' => null,
],
'attachments' => [
    'max_file_kilobytes' => 10240,
],
```

- `HostConfiguration`: `contracts.choice_list_csv`, when set, names a class that implements `ChoiceListCsvProvider` (error, with its row in section 4.3 of the C2 design and in `HostConfigurationTest`). `central.http_timeouts` of C5 already bounds an upload below half of `operations.running_timeout`.
- Provider: bind `ChoiceListCsvProvider`, `EntityListAttachments` → `UnavailableEntityListAttachments`; register `RestoreConsumedStaleMark` on `OperationFailed` and `SendFormOperationCompletedNotification` on the two outcome events. No command is added: the old `app:update-xlsform-drafts` is `DeployOwnerDrafts`, called by the host.
- `DownloadFile::COLLECTIONS` already serves both `FormBuild` collections; `tests/Support/StoredFiles.php` gains the build cases. `Deletion\OwnerTemplateContent` already removes builds and their media with a form.
- `tests/Architecture/RemovedClassesTest.php` is unchanged: C2 already removed the old jobs and exports.
- Reference app: the published config copy gains the keys; the `Team` panel gets nothing yet (7b). `apps/reference/app` gains a `BuildingForm` listener used by one feature test.
- Docs: core `CLAUDE.md` (State, a "Builds, deploy and publish (C6)" section, the lists), core `README.md` (the hook, the CSV provider, marking forms for host data, the actions), `UPGRADING.md`, `tests/fixtures/README.md`, `apps/reference/tests/Central/README.md` (rows 1, 3, 4, 5, 6, 25), the ledger rows, the Part C plan status, `RESTRUCTURING.md`, and a change log `docs/change-logs/…-part-c-c6-builds-and-deploy.md` linked from this file.

## 13. Test plan

### 13.1 `FakeOdkCentral` additions

The fake already answers forms, drafts, publication (with 409.6), draft attachments, fields and the OData count, and reads `form_id`, `version`, `form_title`, fields and expected attachments from an uploaded workbook, so every deploy test also proves the writer's workbook is readable. C5 adds `loseAnswerOf()` and `duringNext()`. C6 adds:

- `warnOnUpload(string $xmlFormId, array $warnings, int $times = 1)`: answers 400.16 with `details.warnings` to an upload without `ignoreWarnings=true` and accepts the same upload with it. `rejectUpload(string $xmlFormId, string $message)`: 400.15 either way.
- Read-only inspectors, so a test asserts Central's state and not the client's calls: `draftOf(int $project, string $xmlFormId): ?array` (`version`, `workbook`, `draftToken`, attachments with their MD5), `versionsOf(): list<string>`, `assignedAppUsers()`.
- `POST …/draft` with no body already copies the published version; it gains a test that attachments and a new token come with it.
- `dieAfter(string $method, string $route)`: handles the request, then throws a `WorkerKilled` test exception from the client call, to stand for a worker that died after Central acted. (`loseAnswerOf()` covers the lost answer; this covers the lost process.)
- Fixtures to record on the local Central and move to "Recorded": `form-draft.json` after a restore, `form-draft-attachments.json` with a `hash`, `problem-400.16.json` for a real warning, the body of `POST …/draft` and of `POST …/draft/publish`. `FakeOdkCentralShapeTest` gains a case per file.

### 13.2 Package tests against the fake

| File (`tests/Unit/…`) | Cases |
| --- | --- |
| `Forms/Build/XlsformWriterTest` | Read back with the workbook reader of C3: column order of each sheet; `it('writes each text under label::Name (tag) for every language of the form')`; `it('leaves a missing text blank and never fills it from another language')` (L02); zeros, `007` and a value starting with `=` survive (F11); `bind::` and other extra columns under their original headers; closing rows as `end group` and `end repeat` with no name; `it('writes each list once, whichever modules use it')` (L01); `it('writes choices in template order')` (L03); `it('writes the owner's choices after the template's, also after a re-import')` (L04); `it('leaves a hidden choice out of the workbook')` (L05); `it('writes the stored Central form id and the form's title, never a slug of the title')`; `it('writes the template's instance_name when every question it names is in the form')` and `it('leaves instance_name out and records the missing questions')` (L28); `it('writes default_language only for a language of the form')` and `it('writes the same settings row every time for one build')` (L29); other template settings (`style`) are kept; the writer makes no query |
| `Forms/Build/BuildInputsTest` | `it('gives the same hash for the same form on another day, revision, operation and version')`; `it('changes when a generated CSV's bytes change')`; `it('changes when a referenced file changes')` (L89); one test per hashed part (a label, a choice order, a language order, a setting, an expression, an extra column); `it('gives an owner variant identical to the template's content the same hash')` (L67); `it('changes only the mapping hash for a mapping-only change')` (M1); the manifest's keys and that hidden choices and owner additions are in it (L90) |
| `Forms/Build/ChoiceListCsvTest` | The default table's headers and rows; `it('leaves a hidden choice out of the choice-list CSV and adds the owner's')` (L05); the bytes for quotes, commas, new lines and non-ASCII text; a host provider's table is used and hashed; null falls back; each invalid table is `choice_list_csv_invalid` |
| `Forms/Build/AttachmentCollectorTest` | `it('collects only attachments a row of the form refers to')`; `it('includes the files an owner's module refers to')`; `it('drops the files of a module left out')` (L68, F26 c); an unlinked file is `attachment_missing`; an entity list is `attachment_source_unavailable` |
| `Forms/Build/OwnerDataStructuresTest` | `it('gives an owner's repeat its own table and mapping')`; an owner's question gets an owner variable; a template question remapped to another table gets a shared variable; a retired variable is revived; nothing is removed; two forms converge on one shared variable (`TwoConnections`); a second call writes nothing |
| `Forms/Build/FormBuilderTest` | `it('reuses the draft build when nothing changed')` (L67); reuses the pending build, then the published build; `it('makes a new build for a mapping-only change')`; `it('freezes the mapping in the build')` (L90); `it('includes a module the template gained since the last build')` (L61); `it('refuses a form with a blocking problem and writes nothing')`, the mark and the owner structures included; `it('names the list, the choices and the languages of a missing choice label')` (L36); the number and version rules; `BuildIsImmutable` for each immutable column; the snapshot makes no request and reads no file |
| `Forms/Build/BuildFilesTest` | The workbook and each attachment are stored once on the private disk; `it('completes the files of a build whose worker died')`; a replaced template file is `build_inputs_changed`; `it('never shares a generated file between two builds')` (L37) |
| `Actions/SetAttachmentFileTest`, `SetAttachmentChoiceListTest` | `expectGuarded()`; digests on the media row; the same file or list again writes and marks nothing; a change marks every form of the template; another template's list is refused; too large is refused |
| `Forms/FormStateTest` | One test per row of [section 5](#5-formstate-l32-l39-f7-f10-f22): never deployed, draft current, out of date, published, live behind after a new draft, closed, a queued and a running operation, a last failure and its disappearance after a success, snapshot time, an unfinished publish (L32); `it('says the live form differs from the draft by comparing the two builds')` (L39); no request is made and the query count is the same for one form and twenty (F22) |
| `Actions/ReadFormStateTest`, `DownloadBuildFileTest`, `ReadDraftCredentialTest` | `expectGuarded()`; another owner's form; the exact stored bytes; refused when the draft is not current; the server URL |
| `Central/EndpointsTest` (extended) | Method and URL of the six new endpoint methods; holds the restored draft-attachment case |
| `Central/DraftDeployerTest` | `it('creates the form with publish=false on the first deploy and replaces the draft on the next')`; `it('sends nothing when Central already has this build's draft')`; `it('adopts the form Central already has after a crash and sends no second create')` (L64, F30); a lost answer is one read and no second `POST`; 409.3 on create goes to replace; `it('shows Central's warnings and sends the workbook once more')`; 400.15 is `form_rejected_by_central`; `it('uploads only the attachments whose bytes differ')`; `it('uploads nothing Central does not expect')`; `attachment_not_supplied`; the schema is written once; the token is stored encrypted; no transaction is open during any request |
| `Central/FormPublisherTest` | Publishes with the explicit version; `it('sends nothing when the version is already live')`; a lost answer and a 409.6 are read once; `version_conflict` |
| `Actions/DeployDraftTest`, `PublishFormTest` | `expectGuarded()` (`forms.deploy`, `forms.publish`); `it('refuses a second deploy or a publish while one is queued or running')` (L30); a closed form; no Central configured; the wrong user class; nothing is resolved or sent in the request |
| `Jobs/DeployDraftJobTest` | The checkpoints in order; `it('moves the draft pointer only in the last write')`; `it('dispatches FormDraftDeployed after the completing transaction commits')` and never for a failure (L34); `it('never dispatches FormPublished')` (L39); `it('leaves the form marked when it is edited after the snapshot')` (L31); `it('restores the consumed mark when the run fails, is killed or times out')`; `it('builds from what a BuildingForm listener wrote')` (L52); a throwing listener; `it('fails quietly with owner_inactive when the owner is gone or inactive')` (L38); `it('releases the lock when it fails')` (L30); `it('does not let an owner's edit extend or release the lock')` (L57); `it('keeps the first failure on its own operation and completes on the second run')` (L64); an unchanged form makes no write on Central; every failure code of [section 10](#10-events-notifications-and-failure-codes) from its cause |
| `Jobs/PublishFormJobTest` | `it('publishes the current draft without a new build')`; `it('restores the draft from the published version and keeps the snapshot time')`; `it('creates no version on a repeat publish')` (L58, F38, P18); `it('refreshes a changed draft first')`; `it('publishes a new version after a mapping-only change')` (L90, M1); `it('grants access to the named app users only')` and `it('resumes access and the draft after a crash')` (L91); killed after publication, one live version; `it('emits FormPublished once')`; `it('releases the build lock when publication fails')` (L35) |
| `Central/ConcurrentDeployTest` | `TwoConnections`, no wrapping transaction: two starts give one operation; a start during a running job is refused; three forms of one owner provision one project |
| `Actions/DeployOwnerDraftsTest`, `DeployTemplateDraftsTest` | `expectGuarded()`; only marked and never-deployed forms; one operation per form with a shared `batch`; a busy form is reported and the rest start; denied forms are reported for a template; a closed form; no request in the action |
| `Actions/DeleteFormTest` (extended) | `it('deletes the form on Central only after the local delete has committed')` (P17, with `duringNext()` asserting the row is gone when the `DELETE` arrives); `submissions_on_central` refuses and removes nothing; a never-deployed form makes no request; a failed Central delete is logged and the impact returned |
| `Architecture/BuildWritesTest`, `DraftTokenTest` | Writers of `odk_form_builds`; readers of `draft_token` |
| `Headless/NotificationPipelineTest` | See 13.3 |

Reference app (`apps/reference/tests/Feature/Deploy`): the seeded profiles against `DeployDraft`, `PublishForm`, `DeployOwnerDrafts` and `DownloadBuildFile` (allowed, denied, another team's user) over `Http::fake`; one test that a host `BuildingForm` listener's replacement is in the build.

### 13.3 Restored skips

`grep -rn "restoreIn('C6'" packages apps/reference/tests` finds eleven lines in four files.

| Test | Restored as |
| --- | --- |
| `Unit/Services/OdkFormMediaServiceTest.php:168` "getDraftAttachments GETs the draft attachment list" (its id is L93, a C8 row) | `EndpointsTest`: `FormsEndpoint::draftAttachments()` requests `GET …/draft/attachments` and reads `name`, `exists`, `blobExists`, `datasetExists`, `hash`. C6b. Not L93's final proof |
| `Unit/Exports/XlsformSettingsExportTest.php:21` "uses the odk_id as the form_id" (L28, L29) | `XlsformWriterTest` "writes the stored Central form id and the form's title, never a slug of the title", with `allow_choice_duplicates = yes`. C6a |
| `Unit/Exports/XlsformSettingsExportTest.php:34` "exposes the expected headings and sheet title" | `XlsformWriterTest` column order of the `settings` sheet (the headings now include `default_language`). C6a. The file is removed once both cases have moved |
| `Unit/Services/UpdateXlsformTitleInFileTest.php:41` "writes the form title and a slug form_id" (L28, U28) | The same writer test: the title assertion is kept, the slug half is dropped. C6a |
| `Unit/Services/UpdateXlsformTitleInFileTest.php:51` "keeps the deployed odk_id as the form_id" (L27–L29) | `XlsformWriterTest`: the form id is the stored one whatever the title and the template's own `form_id` setting. C6a. The file's third, unskipped case stays where it is |
| `Headless/NotificationPipelineTest.php:74` success payload to a host actor | Re-pointed at `DeployDraftJob`: the requester gets the completion notification, not kept. C6b |
| `:93` deleted queued actor | Re-pointed at `DeployDraftJob` and `PublishFormJob` with L62's rule: the requester, else the administrators |
| `:117` "clears processing and delivers deployment failures to the initiating actor first" | Both jobs: the lock is released and the requester is told first |
| `:144` secondary recipient or transport failures | Both jobs: contained and logged after the run is closed |
| `:235` "rejects invalid authenticated actors before marking forms as processing" | `DeployDraft` and `PublishForm` refuse a user of the wrong class before any operation exists |
| `:247` export failure truncation | Not C6's: the skip is re-labelled `restoreIn('C10', 'L62, P35', …)`. Said here so it is not lost |

L62's final proof stays with C9, as the skips say.

### 13.4 Scenario

`tests/Unit/Scenarios/DeployAndPublishScenarioTest.php`, one arrangement over `template-v1.xlsx` and `template-v2.xlsx` with two owners, A and B, each with a shared app user and A with one enumerator app user, asserting the fake's state at each step:

1. Both deploy. Each project has one form with a draft, the linked `villages.csv` and `logo.png` are on both drafts, A's CSV lacks the choice A hid.
2. Both publish. One version each; the shared app users and A's enumerator are assigned to their own form only; a draft with the published version is back; `FormState` reads `Published`.
3. B publishes again: no new version, no event.
4. A adds a choice and renames a label. A's form reads `DraftOutOfDate`, B's does not (F35). A deploys: build 2, a new draft version, live still version 1, `LiveState::Behind`. A publishes: two versions, the second live.
5. A undoes the change and deploys. What is live is now build 2, so the content of build 1 is a third build with a third version, which A publishes: an old version is never published again. A then edits, deploys, undoes the edit and deploys again: the published build is reused, the draft is restored from it and a publish makes no version.
6. An administrator replaces `logo.png`: both forms are marked; each deploy uploads the logo and nothing else.
7. `template-v2` is imported: the first deploy of each owner contains the new module (L61) and the import's check form in the platform project is the only thing the import touched on Central (L35).
8. An administrator maps the root of the template to another table: both forms are marked; B publishes: a new version whose workbook differs only in `version`; the earlier builds keep their mapping (M1, L90).
9. A's deploy is killed after the form's draft was replaced (`dieAfter`): the next deploy sends no workbook and completes; the first operation holds the first cause (L64).

### 13.5 Real ODK Central

In `apps/reference/tests/Central`, run as the C5 design describes (9.5), on projects the package creates under the sandbox prefix. `CentralSandbox` gains `submitToDraft(string $draftToken, int $projectId, string $xmlFormId, string $xml)`, `versionsOf()`, `draftOf()` and loses `publishForm()`, which C5 added to stand in for this milestone.

| File | Runbook | Checks |
| --- | --- | --- |
| `DraftDeployTest` | 3 | From a fresh install through actions only (import, distribute, `DeployDraft`, the job run inline): the owner's project has the form with a draft whose version is the build's; both attachments exist; the stored schema equals Central's fields; a second deploy sends no workbook; a deploy after a changed CSV uploads that file only. Records the draft and attachment fixtures |
| `DraftSubmissionTest` | 4 | With `ReadDraftCredential`'s token, two submissions to the draft are accepted |
| `PublishTest` | 5 | `PublishForm`: one live version with the build's version string; a draft with the same version exists again with a new token; `published_build_id` and `draft_build_id` are the same build |
| `RepeatPublishTest` | 6 | A second `PublishForm` leaves Central's version list as it was; after `SetDataMapping` a third makes exactly one more version |
| `InterruptedDeployTest` | 3 (F30) | The local build is put back to `built` and the pointer cleared after a deploy; the next deploy adopts Central's draft without a 409 |
| `WarningsTest` | — | A workbook Central warns about is deployed, with the warning on the operation. Records `problem-400.16.json` |
| `AppUserAccessTest` (C5's, now with a real publish) | 1 | The checks of C5 9.5 on forms published by `PublishForm` (L91): the enumerator's token lists, downloads and submits its form only; revocation is immediate; no project-level role |
| `DeleteFormTest` | 25 | A published form with a submission on Central is refused with `submissions_on_central`; without one, it is gone locally and then on Central |

Not run on real Central in C6: three queue workers racing (the lock is the database's and is proved on MySQL with two connections; the reference app's end-to-end pass with three workers is the release-readiness check of the plan), and a stopped Central.

### 13.6 Ledger rows

| Row | Passing tests to record |
| --- | --- |
| L01 | `XlsformWriterTest` "writes each list once, whichever modules use it" |
| L02 | `XlsformWriterTest` "leaves a missing text blank and never fills it from another language"; `FormBuilderTest` "refuses a form with a blocking problem and writes nothing" |
| L03 | `XlsformWriterTest` "writes choices in template order" |
| L04 | `XlsformWriterTest` "writes the owner's choices after the template's, also after a re-import" |
| L05 | `XlsformWriterTest` "leaves a hidden choice out of the workbook"; `ChoiceListCsvTest` "leaves a hidden choice out of the choice-list CSV and adds the owner's" (the translation input is C7's own test) |
| L28 | `XlsformWriterTest`, the two `instance_name` cases |
| L29 | `XlsformWriterTest` "writes default_language only for a language of the form", "writes the same settings row every time for one build" |
| L30 | `DeployDraftTest` "refuses a second deploy or a publish while one is queued or running"; `DeployDraftJobTest` "releases the lock when it fails"; `ConcurrentDeployTest`; expiry is C2's `TimeoutTakeoverTest` |
| L31 | `DeployDraftJobTest` "leaves the form marked when it is edited after the snapshot" |
| L32 | `FormStateTest` |
| L34 | `DeployDraftJobTest` "dispatches FormDraftDeployed after the completing transaction commits" |
| L35 | `PublishFormJobTest` "releases the build lock when publication fails"; scenario step 7 |
| L36 | `FormBuilderTest` "names the list, the choices and the languages of a missing choice label"; `DraftDeployerTest` 400.15 case |
| L37 | `BuildFilesTest` "never shares a generated file between two builds"; `ConcurrentDeployTest` |
| L38 | `DeployDraftJobTest` "fails quietly with owner_inactive when the owner is gone or inactive" |
| L39 | `DeployDraftJobTest` "never dispatches FormPublished"; `FormStateTest` "says the live form differs from the draft by comparing the two builds" |
| L52 | `DeployDraftJobTest` "builds from what a BuildingForm listener wrote"; the reference app's listener test |
| L57 | `DeployDraftJobTest` "does not let an owner's edit extend or release the lock" |
| L58 | `PublishFormJobTest` "publishes the current draft without a new build", "restores the draft from the published version and keeps the snapshot time", "creates no version on a repeat publish"; real Central `RepeatPublishTest` |
| L61 | `FormBuilderTest` "includes a module the template gained since the last build"; scenario step 7 |
| L64 | `DraftDeployerTest` "adopts the form Central already has after a crash and sends no second create"; `DeployDraftJobTest` "keeps the first failure on its own operation and completes on the second run"; real Central `InterruptedDeployTest` |
| L67 | `FormBuilderTest` "reuses the draft build when nothing changed"; `BuildInputsTest` "gives an owner variant identical to the template's content the same hash" |
| L68 | `AttachmentCollectorTest`, the three cases; `DraftDeployerTest` "uploads nothing Central does not expect" |
| L89 | `BuildInputsTest`, the three cases |
| L90 | `BuildInputsTest` manifest case; `FormBuilderTest` "freezes the mapping in the build"; `OwnerDataStructuresTest` "gives an owner's repeat its own table and mapping"; `PublishFormJobTest` "publishes a new version after a mapping-only change"; scenario step 8 |
| L91 | `PublishFormJobTest` "grants access to the named app users only", "resumes access and the draft after a crash"; real Central `AppUserAccessTest` |

## 14. What C6 changes in earlier milestones' code

- `Forms\ProblemCode`: two cases ([section 4.1](#41-what-a-build-carries-l68-f26)). `FormValidator` is otherwise unchanged; its comment that entity-list attachments are "decided at build" becomes true.
- `Support\MarkFormsStale`: `consume()`, `restore()`, `HOST_DATA`, `ATTACHMENT`; its docblock ("until C6 clears them after a build") is corrected to "consumed at the snapshot".
- `Operations\OperationFailure::fromThrowable()`: two arms.
- `Actions\DeleteForm`: the Central steps and the docblock.
- `Central\FormsEndpoint`: six methods.
- `Enums\BuildStep`: `isBefore(self $other): bool`, for `BuildProgress` and `FormState`. No new case.
- `Models\FormBuild`: nothing. `Models\Form`: nothing.

## 15. Schema fit

| Design says | Built schema | How C6 carries it |
| --- | --- | --- |
| "Persist the pending build, workbook, intended Central identity and version before the first remote form write" | `central_version` NOT NULL, unique per form; media collections | The row is inserted and the files stored before `DraftDeployer` is called |
| "Reuse a matching draft"; M1 | `input_hash`, `mapping_hash`, index `(form_id, input_hash)` | Compared for the draft, pending and published builds |
| "Clear only the hint covered by that snapshot … restoring it on failure" | `stale_since`, `stale_reason`, `odk_operations.context` | Consumed in the snapshot transaction, kept in `context.consumed_stale`, restored by the `OperationFailed` listener |
| "Upload and record attachments individually" | `progress` JSON | `progress.attachments.{name}`, and Central's own MD5 as the truth |
| "Read back the schema" | `schema`, written once | `BuildProgress::recordSchema()` |
| "Resume unfinished access or draft restoration" | `step` with seven values, `central_assigned_at` | `step` records, Central is read |
| "Without changing the snapshot time" | `created_at`, `deployed_at`, `published_at` | The snapshot time is `created_at`; a restored draft touches neither |
| "Show a test link and QR only for a current, unexpired draft" | No column for a draft token | Kept encrypted inside `progress`; `FormState::canTestDraft()` |
| `FormState` "reads local draft, published and closed pointers plus operations" | Those columns | Derived on read; no state column |
| "Retain the workbook and reproducible attachment inputs" | `workbook` and `attachments` collections | A copy of each file per build. A static file is therefore stored once per build that uses it ([question 5](#16-open-questions)) |
| "Create … owner additions at build" (A8) | `odk_data_tables`, `odk_data_mappings` and `odk_variables` take an owner | As built |
| A file's digest without reading the file | `media.custom_properties` | `sha256`, `md5`, `bytes` written by `SetAttachmentFile` and `BuildFiles` |
| "A deploy that did not finish" | No column | The newest `deploy` or `publish` operation of the form |
| Draft batches | `odk_operations.parent_id` exists but there is no batch type | `context.batch`; no parent row |
| "Include the selected team-only modules **and their files**" (L68) | `odk_template_attachments` is unique on `(template_id, name)` and has no owner | **Cannot be carried.** An owner's question can refer to a file the template defines, and gets it. A file only one owner has would need `owner_id` and the generated `owner_key` on `odk_template_attachments` with the unique key `(template_id, owner_key, name)`, a change to the resolver's lookup and an owner-scoped upload action. Not proposed for C6: no host need for it is recorded (Groundswell's host-managed modules read choice-list CSVs, which `ChoiceListCsvProvider` makes owner-specific), and such a form is refused clearly with `attachment_missing`. See [question 6](#16-open-questions) |
| An owner's explicit mapping for its own repeat | The row can exist | Only the default made by the build; no action (C4 question 3 stands) |

No column is added, and no migration is proposed.

## 16. Open questions

Each has a default, so nothing blocks implementation. None needs the product owner before work starts. Two are worth their decision before C6b merges, because they decide what a team can and cannot do: 6 (a team's own files) and 9 (deleting a form that ODK Central still holds submissions for).

| # | Question | Default taken | Alternative |
| --- | --- | --- | --- |
| 1 | Central's warnings on a team's form | Sent with `ignoreWarnings=false`; on 400.16 the warnings are kept on the operation and the upload is sent once with `true` | Treat a warning as a failure; or always send `true` and never see them |
| 2 | How the draft is restored after a publish | `POST …/draft` with no body: Central copies the published version and its attachments | Upload the stored workbook and every attachment again |
| 3 | Where the draft token lives | Encrypted inside `odk_form_builds.progress`, read only by `ReadDraftCredential` | Read it from Central each time a screen asks (a request per render, F22); or a new encrypted column (a migration) |
| 4 | When a draft may be tested | Only while the draft is current (no stale mark) and the form is open | Also while out of date, with a warning |
| 5 | Static files copied into every build | Copy: each build is self-contained and exact | Keep only the digest and read the template's file, which loses the bytes of a replaced file; or content-addressed storage |
| 6 | A file that belongs to one owner's module | Not supported: only files the template defines. Refused with `attachment_missing` | The migration of [section 15](#15-schema-fit) and an owner upload action |
| 7 | The pre-build hook as an event | `Events\BuildingForm`, dispatched synchronously; listeners must not be queued | A contract `Contracts\FormBuildPreparer` in `contracts.*`: one implementation, synchronous by construction |
| 8 | Version string | `{YmdHis UTC}.{build number}` | The build number alone, which collides on Central after a form is deleted and made again |
| 9 | Deleting a form that Central has submissions for | Refused (`submissions_on_central`), from one read before the local delete; Central's copy is deleted after the local commit | Delete regardless and rely on Central's 30-day trash; or refuse every deletion of a published form until C9's final pull |
| 10 | A form left on Central when its delete fails after the local commit | Logged with its ids; adopted if the form is made again | A table of pending remote deletions (a migration) and a retry command |
| 11 | A shared variable created by an owner's deploy (a template remapped to a table that lacks the variable) | Created by the first build that needs it, under `forms.deploy` | Create them in `SetDataMapping`, reversing C4's "the build does" |
| 12 | When `FormPublished` is emitted | Once, by the run that finishes access and the restored draft | As soon as the version is live, before access |
| 13 | An unchanged deploy | Completes, with `FormDraftDeployed::$changed = false` | No event |
| 14 | A changed attachment marks every form of the template | Yes; unaffected forms reuse their build and lose the mark at their next deploy | Resolve every form to mark only the ones that use it |
| 15 | Default columns of a choice-list CSV | `name`, `label` (default language), `label_{tag}` per language, the list's extra fields | `name` and `label` only |
| 16 | `default_language` when the template's is not a language of the form | The form's first language, with a warning (C4, L86). L29's "left out" is read as "never a language the form lacks" | Leave the setting out and let Central choose |
| 17 | `DeployTemplateDrafts` is not in the design | Ship it: it replaces the old `app:update-xlsform-drafts` for an administrator after an import | Only `DeployOwnerDrafts`, called per owner by the host |
| 18 | A form put back to what is live | The published build is reused and the draft restored from it; no new version | Always a new build, and so a new version with identical content |
| 19 | A deploy of a closed form | Refused (`form_closed`) | Allow a draft, refuse only the publish |
| 20 | A pending build that is never deployed | Kept as history with the form | Delete it when a later build replaces it, which needs an exception to `immutable_history` |
| 21 | `Forms\Build` as a sub-folder | Use it | Put the fifteen classes in `Forms\` |

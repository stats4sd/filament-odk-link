# Part C, C3: import, revisions and distribution

Implements [C3 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c3-import-revisions-and-distribution) under [its implementation design](../plans/2026-12-21-part-c-c3-implementation.md). Three stacked PRs: `part-c/c3a-workbook`, `part-c/c3b-import`, `part-c/c3c-distribution`. The design's three "As built" blocks list every difference between it and the code.

## Outcome

A platform administrator can create a template, upload and replace its workbook, set module and list permissions, and distribute it. Each eligible owner gets a form that follows later imports. Nothing is deployed and Central is never called. There is no UI yet; step 7a builds it on these actions.

| Suite | Before C3 | After C3a | After C3b | After C3c |
| --- | --- | --- | --- | --- |
| Core | 1,208 passed, 99 skipped | 1,460 passed, 86 skipped | 1,607 passed, 78 skipped | 1,698 passed, 78 skipped |
| Filament | 25 passed, 1 skipped | 25, 1 | 25, 1 | 25, 1 |
| Reference | 129 passed, 8 skipped | 134, 8 | 135, 7 | 147, 7 |

PHPStan passes in both packages with empty baselines. Pint passes in all three. No migration was added. No `restore in C3` skip remains.

## C3a: workbook

- `Imports\Workbook`: reader, value objects, parser and validator. Pure: no model, query or container.
- Reads with PhpSpreadsheet's `Xlsx` reader directly, keeping original headers, zero values and expressions (F11). Formulas are never calculated.
- Every issue is reported together, with a code, severity, sheet, row and a translated sentence.
- Rules now enforced: a `module` key on every row, rows of a module together, languages written `Name (tag)` and installed, `or_other` refused, names never rewritten, groups and repeats balanced within a module.
- `InspectTemplateWorkbook` gives immediate feedback with one `SELECT` and no write.
- The upload is untrusted: `.xlsx` only, size limit, row limit before cells load, zip signature check, a 16 MiB cap per zip member, and no exception text in any issue.
- `odk-link:check` warns when the queue's `retry_after` is not above the operation job timeout. The reference app's defaults go from 90 to 660.
- Removed: `XlsImport`, `XlsformTemplateValidator`, `XlsformValidationHelper`, `XlsformValidationException`, their two test files, five legacy-named duplicate test files and the architecture rule that every import class is a Laravel Excel import. All approved.

## C3b: import

- `CreateTemplate` and `ImportTemplate`. One path for first upload and replacement.
- The workbook is stored as a revision before the run starts. `ImportTemplateJob` runs under the template lock and applies everything in one guarded transaction: upsert by natural key, sweep, default data tables, mappings and variables, form sync, then the current revision.
- Importing the same content twice writes no content row and keeps every id. An identical upload adds history only.
- The sweep removes this template's missing base content only. Owner content is never a candidate; a parent an owner depends on is retained and retired.
- Any failure leaves content, the current revision and owner content as they were, with the lock free.
- Central's workbook check sits behind `Central\WorkbookChecker`. Until C5 it is unavailable and the import records that the workbook was not checked.
- `TemplateImportCompleted` and `TemplateImportFailed`. A completed import notifies the requester once.
- `DeleteTemplate` also removes revisions, their files, and the data tables and variables only this template uses.

## C3c: distribution

- `SetModuleSettings` (optional and replaceable independently) and `SetChoiceListSettings`. An import keeps both.
- `DistributeTemplate` makes a form for each eligible owner and reports each outcome. `CreateForm` checks privacy first, seeds one selection per module and never deploys. `WithdrawTemplate` stops new forms; existing ones continue.
- Form sync runs inside the import transaction: a new module goes immediately after its template predecessor, no selection moves, inactive owners are skipped, and changed forms are marked stale. `SyncFormWithTemplate` does the same for one form.
- Changed texts are written in one statement per batch.

## Performance (F15)

A generated workbook: 400 questions, 4 languages, 10 modules, 40 lists of 8 choices, 4 repeats.

| Measure | Limit | Measured |
| --- | --- | --- |
| First import, queries | 250 | 70 |
| First import, time | 10 s | about 0.2 s |
| Re-import of the same content, queries | 60 | 42 |
| Re-import, content rows written | 0 | 0 |
| Replacement with 40 questions and 20 choices relabelled, queries | 250 | 93 |
| The same with 50 forms | 12 more | 4 more |
| Peak memory above baseline | 128 MB | under 8 MB |
| `InspectTemplateWorkbook` | 1 query, 3 s | 1 query, 0.06 s |

The test runs in the normal suite in under three seconds.

## Abilities

No ability was added. Two actions use one that fits poorly, pending a decision on new abilities.

| Action | Ability | Fit |
| --- | --- | --- |
| `CreateTemplate`, `ImportTemplate`, `SetModuleSettings` | `templates.manage` | Good |
| `SetChoiceListSettings` | `choiceLists.manage` | Good |
| `DistributeTemplate`, `WithdrawTemplate` | `templates.publish` | Good |
| `CreateForm` | `forms.deploy` | Poor: it creates a form and deploys nothing |
| `SyncFormWithTemplate` | `forms.deploy` | Poor: it changes form structure and deploys nothing |

## For a reviewer to check by hand

- **A removed repeat's default table is deleted** when nothing else uses it. The design said kept.
- **Collisions.** An owner's replacement module is not reported as colliding with the module it replaces; only another module's questions collide. This is a reading of design section 4.7 made during the build.
- **`SetChoiceListSettings`** does not refuse turning a permission off while owners have already added or hidden choices. What happens to those is left to C4.
- **`SetModuleSettings`** making a module mandatory re-includes it in every form, including inactive owners' forms.
- **Marking.** Forms are marked when the import changed anything, and also when a form gained a module without a content change (an owner reactivated since the last import).
- **Lock order.** Starting an import and `DeleteTemplate` take the template and operation rows in opposite orders. A concurrent pair can deadlock; MySQL rolls one back.
- **Two templates sharing a data table** by override rewrite each other's variable labels on each import.
- **`receivesTemplate()`** is called with a transaction open. It must be cheap and free of side effects.
- **Date cells** arrive as serial numbers. Documented, not handled.

## Not proven

- **Three real queue worker processes.** L63 is proven for three deliveries of one job on two database connections in one process. Three `queue:work` processes are a release check.
- **A real encrypted workbook.** Refused by the zip signature check; no fixture exists.
- **Central's rejection bodies.** Every Central rejection in the suites is scripted. C5 must run the mapping against a real Central.
- **Two requests creating the same owner's form at once.** The unique key refuses the second; the fallback that re-reads the first has no test.

## What C4 must know

- Every action that writes owner content under a template takes `TemplateLock::shared()` first, inside its transaction.
- `MarkFormsStale` is the only writer of `stale_since` and `stale_reason`. Nothing clears them yet; the build must.
- Form sync never removes, re-includes or reorders a selection. A retired module stays selected until the owner removes it.
- `OwnerCollisions` is the query a build must call to refuse an ambiguous form.

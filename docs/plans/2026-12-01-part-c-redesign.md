# Part C: redesign of the ODK Link packages

**Status**: Not Started

*   Written 2026-12-01 as the output of part B, round 2, of [2026-11-27-package-review-and-redesign.md](2026-11-27-package-review-and-redesign.md). It replaces the provisional C list in that plan and section 10 of the first target design. Nothing here has started. Before work begins, the open decisions marked as blocking in section 9 of the [target design](2026-11-27-target-design.md) need answers; "Decisions needed first" below lists them per item.
*   **Why**: [docs/code-reviews/2026-12-01-package-review-round-2.md](../code-reviews/2026-12-01-package-review-round-2.md) (findings F1–F39, P1–P36, U1–U34).
*   **What**: [2026-11-27-target-design.md](2026-11-27-target-design.md), revised 2026-12-01 (schema, actions, behaviour).
*   **Must not be lost**: [2026-11-27-hotfix-requirements-ledger.md](2026-11-27-hotfix-requirements-ledger.md) (rows L01–L81).

## What round 2 changed about the plan

| Before | Now |
| --- | --- |
| Security fixes were "quick fixes inside C10", at the end | **C0, first, and on the staging line too.** The QR-code token has project-manager rights on the Central version Groundswell staging runs, and submission photos are public. |
| The post-publish half "mostly needs targeted fixes" | Ingestion, export, lookups and editing each failed in ordinary use. They are four items (C9–C12), not one. |
| Entity-list sync: "wire it or delete it"; Central user accounts: dead code | Both are in production use on Groundswell. Kept and designed (C10, C12). |
| Required media stayed as they are | Attachments are resolved per form at build time (C1, C3). The current model blocks template replacement (F26). |
| Tests were brought in per item | A test harness item comes first (C13a): the suite runs on MySQL with foreign keys on, or the redesign repeats the blind spot. |
| Schema, models and fresh migrations were three items | One item (C1), as the first target design already proposed. |
| No host-contract work | Explicit host contract, seeds and model guarding (C1): a fresh host could not get to a deployed form. |

## Items

One pull request per item unless stated. Each item names the review findings it closes and the ledger rows it owns. An item is done when every one of its ledger rows names a passing test (the ledger's Status column) and the verification at the end of this file passes.

### C0. Security and safety fixes, now

Small, independent of the redesign, and applied to **both** `dev` and `staging-hotfix-20261026`. This is the one exception to "no port": these are live exposures, not behaviour.

| Change | Closes |
| --- | --- |
| App users get the `app-user` role per published form; the project-level `manager` assignment is removed. A command fixes existing projects: remove the role, assign forms, and (D33) replace tokens. | P1 |
| App-user tokens hidden from serialisation; Groundswell drops `odk_qr_code` from `Team::$appends`. | P6 |
| Submission attachments and workbooks stored on a private disk; a command moves existing files; nothing served from `/storage`. | P30, P24 |
| The submission update route gets `web` and `auth` middleware, a signed URL and an authorisation check; a null `updatedAt` and an unknown id are handled. | P2 |
| Lookup CSVs contain the form owner's records only. | P3 (first part) |
| `odk:trs`, `odk:test-csv-media-generation` and `odk:get-submissions-quietly` deleted. | Commands table |
| The template title and ODK's error text are escaped where they are rendered. | U22 |
| "Replace XLSForm" is refused while an import of that template is queued or running (a plain check on both entry points, until C2 replaces it with a claim). | U4 |
| The admin panel's resources and custom actions refuse users without the configured admin role (a stop-gap until C7). | U6 |

Decisions needed first: D33 (rotate tokens), D34 (where attachments live). Verification: a second replace during an import is refused with a message; a title containing markup is shown as text; a user with no role gets 403 on every admin resource; the P1 probe script from round 2 gets 403 on every row of its table except form list, download and submit; `curl` of a media URL without a session is refused; a guest request to the update route is refused with no call to Central (scenario step 12).

### C13a. Test harness (before C1)

*   Core and Filament suites run on MySQL in CI, with foreign keys on; SQLite stays as a fast local option with foreign keys on.
*   `TestCase` takes its connection from the environment.
*   A reusable fake ODK Central whose responses match the recorded shapes (started in `packages/odk-link-core/tests/Unit/Scenarios/`).
*   The reference app gets synthetic fixture workbooks (a feature-complete one, a second version, invalid ones), seeded users for four roles and two teams, and a script that runs the post-publish scenario against a real Central for release checks.
*   Tests that assert a defect as correct are rewritten to assert the correct behaviour and skipped with the finding id until their item lands.

Closes: F25, U25 (harness part).

### C1. Schema, models, host contract, `ResolveFormDefinition`

The new schema as in section 2 of the target design, as one fresh migration set; thin models with their own guarding; the morph map; the owner contract as methods; a boot-time contract check; language seed command; `ResolveFormDefinition` and `ValidateFormDefinition` as pure reads with tests. No UI, import or deploy yet: this item is proven by building form definitions from fixtures in tests.

*   Closes: F1 (key), F3 (scope), F4, F5, F9, F13 (scopes removed), F19, F23, F24, F28 (key rule), F29, F31, F36 (owner removal as an action), F39; causes 1, 2, 3.
*   Ledger: L01–L12, L15–L19, L21, L24–L27, L41, L43, L50, L53, L54, L66, L74.
*   Decisions needed first: D3, D6, D7, D9, D16, D17. Assumed from evidence: D4.

### C2. Template import as one job

Section 4 of the target design: inspect, claim, parse once, validate, apply, sweep, sync forms, with a `template_imports` record the UI can poll. Settings sheet imported. Round-trip fidelity: every XLSForm column either has a home or is kept under its original header.

*   Closes: F2, F3, F11, F14 (import part), F15, F16, F17, F20 (ids), F26 (a, b, d), F28, F32, F33, F34, F37; U1–U4, U27–U30 (core side); cause 2, 4.
*   Ledger: L12–L15, L17, L18, L20, L23, L27–L29, L55, L56, L62, L63, L65.
*   Decisions needed first: D11, D14, D15, D32.

### C3. Build, deploy, publish and form state

Section 5: `form_builds`, the atomic claim, one resumable job per operation, validation before anything is sent, attachments per form, computed staleness, `MarkFormsStale`, `FormState`, events after commit, error classification with the choice-label diagnostics.

*   Closes: F6, F7, F8, F10, F12 (refusal), F14, F18, F21, F22, F26 (c), F27, F30, F35, F38; P18; causes 4, 5.
*   Ledger: L08, L30–L37, L39, L57–L62, L64, L67, L68, L75, L81.
*   Decisions needed first: D10, D14.

### C4. Labels, locales and owner context

Section 6: the one label resolver, per-string staleness, owner languages and active locale, locale creation and duplication, inactive owners.

*   Closes: F12, F13, F33; cause 6.
*   Ledger: L02, L22, L38, L40, L69–L71.
*   Assumed from evidence: D19.

### C5. Translation round trip in the core

Export on natural keys with blank and filled modes, upload inspection, import as a tracked run, completion and failure handling.

*   Closes: F20; old item C7.
*   Ledger: L41–L49, L72, L73, L76, L77.

### C6. Owner operations and host contracts

Variants (`UpsertOwnerVariant`, workbook import for one variant, clone as replacement), `SetFormModules`, owner-only modules with row-level actions, `BuildingForm` hook, `DeployOwnerDrafts`, download of a build file, what removing an owner does.

*   Closes: F5, F36; the gaps in part 5 of the review.
*   Ledger: L25, L33, L50–L52, L78, L79.
*   Decisions needed first: D5, D23.

### C7. Authorisation and deletion impact

`OdkLinkAuthorizer` with named abilities checked by every action and route; `deletionImpact()` queries; refusals where data would be lost.

*   Closes: U5–U7 (core side), F14 (delete part), P17; U31 (what a notification may contain).
*   Decisions needed first: D18, D27.

### Step 7a and 7b (UI), then the post-publish items

7a (admin runtime clean-up on the new core: U8–U21, U23, U26, U32–U34, and the screens the review lists as missing) and 7b (team components for choices, draft testing, translations, owner forms) come here, because everything they need exists after C7. See section 8 of the target design; decisions D1, D2, D26, D28–D30.

### C8. ODK Central client, provisioning, app users

One `request()` with token recovery, timeouts and one exception type; service split into plain classes; `EnsureOdkProject` out of the model hook with a repair path; app-user actions for both modes of D21.

*   Closes: P20, P22, P27, P28, P29 (what is really dead).
*   The `request()` wrapper alone can land any time after C0.

### C9. Ingestion

Section 7 of the target design: discover, store, attachments, project, host, each with its own state; deletions and review state (D12); builds matched by version, with `ReconcileFormBuilds`; the scheduled poll; grouped notifications; a final poll on archive.

*   Closes: P4, P5, P8–P16, P19, P21, P25, P26, P34, P35.
*   Ledger: L62 (pull part), and the scenario steps in `packages/odk-link-core/tests/Unit/Scenarios/`, each of which loses its `skip` here.
*   Decisions needed first: D35. Assumed from evidence: D22, D25.

### C10. Datasets, lookups and entity lists

Lookup CSVs by owner with shared records; joins by variable id; a way to create lookup records; managed entity lists on Central (ensure, push, adopt, lock); explicit linking of entity-list attachments on every draft.

*   Closes: P3 (second part), P23, P33.
*   Ledger: L80.
*   Decisions needed first: D13 (confirm the core owns the managed sync), D31.

### C11. Export

From each submission's own build, with keys, system fields and a heading row always; memory bounded by chunking.

*   Closes: P32, P26 (export part).
*   Assumed from evidence: D25.

### C12. Submission editing

The route chosen in D20 (recommended: Enketo with Web Forms switched off per form, signed authenticated return), the edit seen by the normal poll, and per-user Central accounts either tidied or removed.

*   Closes: P31, P36, P16 (with C9).
*   Decisions needed first: D20 (route).

### Step 7c

Module editing, picker, forms table with publish and pull, submissions tables, lookup and entity-list screens.

## Order

```
C0  →  C13a  →  C1  →  C2  →  C3  →  C4  →  C5, C6, C7  →  7a  →  7b
                                                         →  C8  →  C9  →  C10, C11, C12  →  7c
```

*   C0 does not wait for anything.
*   C8 to C12 depend on C3 (`form_builds`) and not on C4–C7, so they can run alongside the UI work if there are two people.
*   `dev` is deployable for Groundswell after C7 plus 7a and 7b for the form-definition half, and after C12 for everything it uses today. Until then the staging line remains the only running line (as accepted on 2026-11-27).

## Size

Rough, for one developer who knows the code; not a commitment.

| Item | Weeks |
| --- | --- |
| C0 | 0.5 |
| C13a | 1 |
| C1 | 2–3 |
| C2 | 2 |
| C3 | 2 |
| C4 | 1 |
| C5 | 1 |
| C6 | 1.5 |
| C7 | 1 |
| 7a, 7b | 3–4 |
| C8 | 1 |
| C9 | 2–3 |
| C10 | 1.5–2 |
| C11 | 1 |
| C12 | 1–1.5 |
| 7c | 2 |

About 24 to 28 weeks in total. The original plan's "one week covers B and the start of C" still holds for C0 and C13a; it does not hold for more.

## If time is short

In order of what protects users most for least work:

1.  C0 on both lines.
2.  On the staging line only, as hotfixes with ledger rows: run the import chain on a queue with a single worker, and schedule the poll. The two-worker failure was measured on `dev`; check it on the staging line before changing anything there.
3.  C1–C3: the form-definition half is where real users are today, and where the three critical defects are.
4.  C9 in its smaller form (delete-then-project in a transaction, per-entry try/catch, a unique lock), accepting that late attachments, deletions and review state wait.

## Housekeeping

*   `UPGRADING.md` entry for each breaking change; a change log per pull request, linked from this plan.
*   A hotfix made on the staging line while C is in progress adds a ledger row in the same week and is not ported as code (C0 excepted).
*   `RESTRUCTURING.md`: step "6b" is this plan; its checkboxes follow the items above.

## Verification

*   **Per item**: its ledger rows each name a passing test; core, Filament and reference suites green on MySQL with foreign keys on; fresh-clone PHPStan for schema and provider changes; `migrate:fresh` and `migrate:rollback` both succeed on MySQL.
*   **C1–C3 together**, in the reference app on MySQL with **three** queue workers: upload the feature-complete workbook; import it twice and compare every id; give a team a private choice, a hidden choice, a text override, an extension and a team-only module; replace with the second version; check nothing of the team's changed and the new module is in the first draft; deploy the same form from two browsers at once; publish; press publish again and see no new version on Central.
*   **Fresh host**: on an empty database with only the documented setup steps, an admin reaches a published form through the UI with no tinker, no manual SQL and nothing done by hand on Central. Each missing precondition produces a message that names it.
*   **End of C12**: the scenario against a real ODK Central (the round 2 runbook, kept as a script in the reference app) passes every step, including 2,000 submissions pulled inside default worker limits and a second poll that downloads kilobytes, not megabytes.
*   **Security**: the checks under C0 are part of the release script.
*   **End of C**: the ledger has no open rows; by hand in the reference app as four different users: upload, replace from list and view, add a team entry, hide an entry, upload a translation, deploy twice at once, publish, submit, edit, reject, delete, export.
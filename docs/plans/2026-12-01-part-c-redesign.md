# Part C. Redesign of the ODK Link packages

**Status**: In Progress

C1 is done: the three suites run on MySQL with foreign keys on, the recorded Central fake, scenario inventory, synthetic workbooks, seeded profiles and the real-Central scaffold are in place. C2a is done: the fresh schema, the 27 models and the removal of all code bound to the old schema. C2b is done: boot validation, the access gate, the language installer and private downloads. C2c is done: the operation lifecycle, failure notifications and deletion guards. C2 is complete. C3 is done under [its implementation design](2026-12-21-part-c-c3-implementation.md): workbook validation, template import with revisions, distribution and form sync. C4 is done under [its implementation design](2026-12-22-part-c-c4-implementation.md): owner adaptation, languages, form resolution and validation. C5 is done under [its implementation design](2026-12-22-part-c-c5-implementation.md): the Central client, the workbook check on Central, projects, app users and form access, proved against the fake and on two MySQL connections. Its real-Central steps ran on 2026-12-22 against ODK Central v2026.3.1: session recovery, project provisioning, the workbook check and app-user access pass (20 tests in `apps/reference/tests/Central`), and its fixtures are recorded from that run. A stopped or slow ODK Central, a lost answer and parallel first requests are not shown on a real server. C6 is done under [its implementation design](2026-12-22-part-c-c6-implementation.md): immutable builds with their workbook and files, deploying a draft, publishing with access and a restored draft, owner and template batches, the draft credential and the delete of a form on ODK Central, each step resumable, proved against the fake, on two MySQL connections and, on 2026-12-22, on a real ODK Central v2026.3.1 (runbook steps 1, 3 to 6 and 25: 34 tests in the reference app's real-Central suite). The plan's proof with three workers in the reference app is left to release readiness. C7 to C10 and step 7 remain.

Revised 2026-12-21. The [HTML decision record](../ODK%20Link%20Target%20Design.html#decisions) supersedes the original December proposal. Use the [target design](2026-11-27-target-design.md) for behaviour and schema, the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) for acceptance and the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md) for reproduction evidence. The [parent plan](2026-11-27-package-review-and-redesign.md) preserves the earlier review and Groundswell context. [RESTRUCTURING.md](../../RESTRUCTURING.md) tracks delivery.

## Scope and order

The first release uses the new MySQL schema, runtime admin plugin and team components. It omits extension variants, locales, the Platform and country models, UI publishing, external form reconciliation, platform submission editing and Central accounts for platform users. Keep ingestion of edits made by staff on Central. No staging code changes or in-place database upgrade.

C numbers below replace the old numbering. C13a becomes C1, the fresh schema becomes C2 and the old C12 editing item is deferred. The former 24–28 week estimate covered different work. Re-estimate from the first implementation PRs.

| Order | Core and operational work | UI can start when the corresponding actions exist |
| --- | --- | --- |
| C0 | Staging containment. Handled in the existing live systems, outside this plan. Not a blocker | None |
| C1 → C2 | Test harness, then fresh schema, security and operation foundations | Plugin options, authorisation and reference panel wiring |
| C3 → C4 | Template import, then owner adaptation and resolution | 7a admin workflows and early 7b components |
| C5 → C6 | Central transport and access, then deploy and publish | 7b draft, publishing and access controls |
| C7 → C8 | Translation round trip, then entity lists | Finish 7b and start 7c reference data |
| C9 → C10 | Pull, record processing and archive, then export | Finish 7c and run acceptance |

C0 is not part of this work and does not gate it: start C1 now. The [21 December decisions and defaults](2026-11-27-target-design.md#9-decision-record) resolve the outstanding design questions. Proceed with D3, D6, D26–28 and M1 as confirmed. Revisit other defaults only if implementation gives reason to do so.

C3 can use the recorded fake for the Central check behind a narrow interface. C5 must connect it to the real client. C6 exercises static and choice attachments and defines the entity delivery boundary. Unavailable sources must fail clearly until C8 supplies them.

### How work lands

- Aim for one PR per milestone. Split a large milestone into reviewable PRs if necessary. Keep the milestone open until its acceptance checks pass. UI PRs can follow individual core actions.
- Each ledger row has one owner for **final proof**. Earlier PRs still test their own behaviour. Record the passing test in the ledger when the owning work merges. L70 is retired with its reason. C1 proves the harness itself.
- C2 is a deliberate breaking transition. Inventory callers and tests first. Remove obsolete hooks, resources and jobs or temporarily unregister unavailable workflows across all three projects. Keep a bootable reference app and passing suites. Preserve behavioural tests as executable expectations where possible. Any temporary skip must name its finding or ledger id, owner and restoration milestone. Never skip a failing test for functionality still offered. No compatibility layer or release from an incomplete branch.
- Every PR updates the roadmap, changes the plan status when appropriate, links its change log here and adds breaking changes to `packages/odk-link-core/UPGRADING.md`. Keep published reference config and migrations and dependent lock files in sync. Follow the repo's per-project Composer commands.

## C0. Staging containment

**Handled outside this plan. Not a blocker.** Containment of the existing live systems (old staging app users on Central, old QR credentials, previously public media and workbook URLs, the guest update route, cross-owner CSVs) is being dealt with in those systems by their owners. This plan does not track, verify or record it, and no milestone or release check here waits on it.

No old-line patches, migration commands or credential replacement project in this repo. The security requirements for the new design are unchanged: the new release still needs private storage, authorised actions, escaped output, owner isolation and form-only access. Those checks belong to C2, C5–C6, C8 and step 7. Review P1–P3, P6, P30 and U6.

## C1. Establish the test harness

Run the core, Filament and reference suites on MySQL with foreign keys enabled in CI. Use environment-driven test connections, correct teardown order and fix SQLite-specific assertions. Record the known rollback failure (F39) as a C2 regression. Do not require the existing schema to pass its broken rollback before replacing it.

Extend the [recorded Central fake](../../packages/odk-link-core/tests/Support/FakeOdkCentral.php) and [executable scenario](../../packages/odk-link-core/tests/Unit/Scenarios/PostPublishIngestionScenarioTest.php). Inventory all 24 steps and the separate real-Central runbook. Replace tests that assert defects as correct. Track deferred cases by milestone. Keep synthetic workbooks for two revisions, malformed input, multilingual text, filters, repeats and media. Seed two teams and four permission profiles. Prepare a repeatable reference-app scenario against disposable Central projects.

**Proof** · All three suites can run independently on MySQL. Demonstrate an enforced foreign key, an executed Filament action and a fake Central response matching the recorded shape. Review F25 and U25.

## C2. Fresh schema, contracts, permissions and operations

Implement [design sections 1–3](2026-11-27-target-design.md#2-schema). Introduce all 27 prefixed tables, constraints, generated owner keys, guarded models, morph aliases, language installer, private storage, owner and user contracts, authoriser, operation lifecycle, safe notifications and deletion guards. Replace the reference app's obsolete published schema and seeders. Remove the old guest update route and account hooks. Use an explicit command list. Remove `odk:trs`, `odk:test-csv-media-generation` and `odk:get-submissions-quietly`. Keep submission generation in development tooling only.

**Proof** · Migrate, roll back and migrate again. Boot without global unguarding or manual seeding. Test that a team cannot create a second form from one template and that identically named lists in different templates remain independent. Test missing contract requirements, private template descendants, denied actions, private downloads, route absence, duplicate operation starts, timeout takeover, dispatch failure and stale workers. Test the same protections in each later feature. Review F8, F9, F13, F14, F23, F24, F29, F31, F36, F39, P2, P4, P7, P17, P24, P30, P36 and U5–U7, U31.

**Ledger** · L53, L54, L74, L82, L83, L84.

## C3. Import, revisions and distribution

Implement [design section 4](2026-11-27-target-design.md#4-template-import-and-distribution). Use one path for initial import and replacement. Store separate revisions, inspect and parse original headers, validate before applying, warn about unused lists and report blank module cells. Keep admin module settings. Create default tables, variables and mappings, preserve mapping overrides and sync eligible forms. Protect dependent owner content during a sweep.

**Proof** · Import the same file twice with stable content ids, then replace it under three workers. Concurrent replacement is refused. Inject a failure and verify that the last good revision and owner data remain usable. Compare one-worker results. Check cascade filters, renamed or missing choices, unknown languages, headers, zero values and unlinked attachments. Measure a four-language, roughly 400-question workbook against F15. Review F1–F4, F6, F11, F14–F17, F21, F26, F28, F32, F34, F37 and U1–U4, U27–U30.

**Ledger** · L12, L13, L14, L15, L16, L17, L18, L19, L20, L22, L26, L27, L55, L56, L63, L65, L85.

## C4. Owner actions and form resolution

Implement [design section 5](2026-11-27-target-design.md#5-resolve-translate-and-validate) through validation. Include module selection, replacements, owner questions and lists, hidden choices, text and languages. Implement host-managed replacements, discard and changed-base warnings. Expose one pure definition for preview, build and translation. Test ownership and staleness on every mutation.

**Proof** · Resolve two owners against the same template. Replace a module, reorder, hide and restore choices and add team-only questions. Import version two and verify both resulting definitions. Check inactive owners, duplicate names, missing labels, stale translations and no-op saves. Review F5, F6, F12, F13, F19, F33, F35.

**Ledger** · L06, L07, L08, L10, L21, L24, L25, L40, L50, L51, L66, L69, L71, L75, L78, L81, L86.

## C5. Central client and provisioning

Implement transport and access from [design section 6](2026-11-27-target-design.md#6-central-builds-and-publishing). Wire template checks to the shared test project. Provision projects and app users on demand, including per-enumerator assignments and revocation. Separate credentials by endpoint and account. Prevent duplicate creation under simultaneous requests.

**Proof** · Exercise session recovery, bounded timeouts, interrupted creation and parallel first requests. On disposable Central verify that credentials only list, download and submit granted forms and that revocation works. Recheck with actual C6 publication. Review P1, P6, P20, P22 and the review's command and service inventory.

**Ledger** · L87, L88.

## C6. Build, deploy and publish

Implement the remaining [section 6](2026-11-27-target-design.md#6-central-builds-and-publishing) actions. Apply M1 to draft reuse and version identity. Capture mapping and choice history, validate resolved content, persist before remote mutation, resume each step and compare deterministic hashes. Support private build downloads, local state, owner draft batches and after-commit events.

**Proof** · Use the reference app through actions on MySQL with three workers. Race two starts, edit during upload, kill a worker after remote creation and again after publication, then retry. Verify one live version, correct access and a restored draft. Repeat an unchanged publish. Change only a file, a generated CSV and a mapping in separate tests. Check the first draft after replacement and the stored workbook against the source columns. Review F7, F8, F10–F12, F18, F21, F22, F26, F27, F30, F38 and P18.

**Ledger** · L01, L02, L03, L04, L05, L28, L29, L30, L31, L32, L34, L35, L36, L37, L38, L39, L52, L57, L58, L61, L64, L67, L68, L89, L90, L91.

## C7. Translation round trip

Export the resolved form, inspect, confirm and import under a form operation. Test both blank and filled modes, changed source text, reordered language columns, hidden or foreign choices, rejected replacements and retry cleanup. Notify and link to the form. Review F20.

**Ledger** · L41, L42, L43, L44, L45, L46, L47, L48, L49, L72, L76, L77, L92.

## C8. Entity lists

Implement both delivery modes in [design section 7](2026-11-27-target-design.md#7-reference-data-submissions-and-export). Resolve owner-filtered CSVs and link Central lists on every draft. Use CSV for shared lists. Admins maintain shared lists and teams or hosts maintain their own (A7, D31). Exercise concurrent adoption, interrupted push, deletion, duplicate property prevention and the first and subsequent deploys against Central. Review P3, P23, P33.

**Ledger** · L80, L93.

## C9. Pulls, records, host processing and archive

Implement staged ingestion, scheduled and manual pulls, hard deletion, rejected-state handling, idempotent JSON record creation, revision-aware host callbacks and resumable archive. Close collection before the final pull. Unknown build versions are stored and flagged. Staff corrections on Central flow through the poll. Remove obsolete edit-return scenarios only after testing route absence and corrected submissions in a non-UTC host.

**Proof** · Run the applicable ingestion scenarios, including concurrent pulls, delayed photos, worker interruption, callback replay, deletion, rejection, archival and an older form version arriving after a new publish. Run the [two-template example](2026-11-27-target-design.md#two-templates-feeding-one-data-table) and check both records in `main_indicators`. Remap one template and publish. Verify that only submissions from its new version follow the new mapping, including when older submissions arrive late or are edited. Check grouped notifications across imports, deploys and pulls. Review P5, P8–P17, P19, P21, P25, P26, P31, P34, P35.

**Ledger** · L62, L94, L95, L96, L97, L101.

## C10. Export

Write bounded chunks using historical build definitions. Verify a multi-version sheet after a question rename, repeat removal and replacement of a choice. Assert parent links, system columns, headings on empty sheets, rejection filtering and owner isolation. Measure memory at the scenario scale. Review P26 and P32.

**Ledger** · L98, L99.

## Step 7. Runtime UI alongside Part C

Keep `OdkLinkAdmin` and the host-composed team components. Use real panels in the reference app. Test every action with an allowed actor, a denied actor and another team's user. Include direct requests, escaped HTML, safe errors, query counts, translated labels, polling without broadcasting and documented notification setup. Cover U1–U34 across the three slices.

- **7a · Admin** after C3–C4. Template upload and replacement from list and view, operations and revisions, module settings, distribution, mappings, lists, deletion impact and read-only owner context. Test a host-authorised user without a Stats4SD role. Verify read-only team customisations for authorised platform admins, denial of direct writes and the effect of an explicit host edit grant. Verify Central checks after C5. **Ledger** · L23, L102.
- **7b · Team forms** after the relevant C4–C7 capabilities. Module picker, replacements, questions, choices, languages, translation confirmation, testing, QR access, publish and viewer guidance. Race deploys from two browsers here. **Ledger** · L09, L11, L33, L59, L60, L73, L79.
- **7c · Data and operations** after C8–C10. Admin and team entity lists, records, pull, submissions, archive, export and authorised retries. **Ledger** · L100.

## Verification and release readiness

- **Per implementation PR** run the three project suites in their respective directories, Pint and applicable PHPStan checks. Use MySQL from C1 and test fresh install and rollback from C2. Verify schema and provider changes on a clean checkout. No new baseline entries. Restore scenario tests at the milestone that fixes them.
- **Fresh host** after the UI is available, use only documented setup to reach a published form with no manual SQL, tinker or manual Central provisioning. Verify private media, role restrictions and cross-owner checks.
- **End to end** run the reference app with four roles, two teams and three queue workers. Upload, replace from both entry points, add and hide choices, replace a module, insert a team-only module, translate, deploy concurrently and publish twice. Submit through Central, edit there, reject, delete, pull and export. Confirm a closed owner's final submissions remain readable.
- **Real Central** replay the [round-two runbook](../code-reviews/2026-12-01-package-review-round-2.md#part-4-evidence-runs) with superseded steps explicitly accounted for. Pull 2,000 submissions within default per-job limits, demonstrate a metadata-only repeat poll measured in kilobytes and stress at 5,000. Include recovery after worker loss.
- **Exit** every active ledger row names a passing test. No temporary transition skips remain. Review Groundswell against the finished packages before planning its rebuild and cutover. Package acceptance alone does not migrate a host.

## Implementation change logs

- C1: [2026-12-21-part-c-c1-test-harness.md](../change-logs/2026-12-21-part-c-c1-test-harness.md)
- C2a: [2026-12-21-part-c-c2a-schema-and-models.md](../change-logs/2026-12-21-part-c-c2a-schema-and-models.md)
- C2b: [2026-12-21-part-c-c2b-host-api.md](../change-logs/2026-12-21-part-c-c2b-host-api.md)
- C2c: [2026-12-21-part-c-c2c-operations.md](../change-logs/2026-12-21-part-c-c2c-operations.md)
- C3: [2026-12-21-part-c-c3-template-import.md](../change-logs/2026-12-21-part-c-c3-template-import.md)

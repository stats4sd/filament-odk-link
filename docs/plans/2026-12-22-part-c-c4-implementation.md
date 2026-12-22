# Part C, milestone C4: implementation design

**Status**: Completed

Change log: [docs/change-logs/2026-12-22-part-c-c4-owner-content.md](../change-logs/2026-12-22-part-c-c4-owner-content.md).

**As built.** Where the code differs from the sections below:

- **Section 1.** `ModuleContent`, `ModuleRow` and `ModuleContentStore` landed in C4a, because `SetOwnerText` recomputes the content hash of an owner's variant. The C4b refusal reasons and sentences landed in C4a too.
- **Section 7.** One class, `Forms\ModuleContentStore`, reads and writes a variant's rows; there is no separate reader, writer or `QuestionData`. A question is given as a `Forms\ModuleRow`. `AddOwnerQuestion` takes the name of the row to follow (`?string $after`), not a row. `CreateOwnerModule::handle(by, form, key, label, ?Module $after, ManagedBy)`.
- **Section 7.** `ReplaceModule` does not compare hashes to detect "nothing changed": the store writes only what differs and says whether it wrote, which also covers text changed with `SetOwnerText` since the content was last given.
- **Section 7.** Text: whole content (`ReplaceModule`, `ImportModuleReplacement`) writes the text it gives and keeps the owner's text it does not mention on a row that stays. `UpdateOwnerQuestion` makes that one question's text exactly what is given.
- **Section 7.** `ReplaceModule` on an owner's own module stores the content and may leave it empty. `DiscardReplacement` and `ConfirmReplacement` on an own module are `no_replacement`.
- **Section 7.** `CreateOwnerChoiceList` marks nothing: a list no question uses changes nothing a form is built from.
- **Section 7.** `UpdateOwnerQuestion` checks the form for the new name only when the name changes.
- **Section 8.** `FormDefinition::toArray()` is not built: the build manifest of C6 decides its shape. `DefinitionProblem::message()` uses `trans_choice()` when a problem has a `count`.
- **Section 8.** A module with no variant at all resolves to nothing (it cannot happen through the actions). `entity_list` attachments are not reported as missing: C6 and C8 decide.
- **Section 10.** There is no single dataset over every mutation: each action's own test file holds its guard, other-owner, marking and no-op cases, and `tests/Architecture/OwnerContentLockTest.php` holds the list of actions to `OwnerContent`.
- **Section 11.** Every default was taken.

Implementation design for [C4 of the Part C plan](2026-12-01-part-c-redesign.md#c4-owner-actions-and-form-resolution). It turns [section 5 of the target design](2026-11-27-target-design.md#5-resolve-translate-and-validate), through validation, into classes, signatures, rules and tests, on what [C2](2026-12-21-part-c-c2-implementation.md) and [C3](2026-12-21-part-c-c3-implementation.md) built. Acceptance is in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) (L06–L08, L10, L21, L24, L25, L40, L50, L51, L66, L69, L71, L75, L78, L81, L86). The findings it closes are F5, F6, F12, F13, F19, F33 and F35 of the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md).

Out of scope: the translation file round trip (C7), Central (C5), building a workbook, `input_hash`, creating owner data structures and clearing the stale mark (C6), entity lists (C8), any Filament UI (step 7).

**No migration is needed.** Section 9 lists where a rule is carried by convention.

Conventions:

- "Base content" and "owner content" as in the C3 design. "Own module" is a module with an owner. "Replacement" is an owner's variant of a template module.
- Every owner action is `handle(Actor $by, Form $form, …)`. The form names the owner and the template, and proves the owner has a form of that template (the converse of `DeleteForm`, C2 design 5.9). The gate is called with the form as subject, so owner derivation, `OwnerInactive` and the host authoriser all apply.
- A target (module, row, list, choice) that is not under the form's template, or belongs to another owner, is refused with `OwnerMismatch` before anything is read from it.

## 1. Delivery

Two stacked PRs. Each keeps the three suites green on MySQL, PHPStan clean with empty baselines and Pint clean.

| PR | Branch | Contents |
| --- | --- | --- |
| C4a | `part-c/c4a-owner-content` | `Forms\OwnerContent` (the one transaction every owner mutation runs in), `Exceptions\OwnerContentRefused`, `SetFormModules`, the choice actions (`AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `HideChoice`, `UnhideChoice`), `SetOwnerLanguages`, `SetOwnerText`, the resolver (`Forms\FormResolver`, `FormDefinition` and its parts), `Forms\FormValidator`, `Actions\ResolveFormDefinition`, `Actions\ValidateFormDefinition`, the architecture rule for the template lock |
| C4b | `part-c/c4b-modules-and-mappings` | `Forms\ModuleContent` and its writer, `CopyModuleForOwner`, `ReplaceModule`, `ImportModuleReplacement`, `DiscardReplacement`, `ConfirmReplacement`, `CreateOwnerModule`, `UpdateOwnerModule`, `DeleteOwnerModule`, `AddOwnerQuestion`, `UpdateOwnerQuestion`, `DeleteOwnerQuestion`, `CreateOwnerChoiceList`, `DeleteOwnerChoiceList`, `SetDataMapping`, event `ModuleReplacementChanged`, the two-owner scenario over `template-v1` → `template-v2`, restored skips, ledger, roadmap, change log |

The resolver lands in C4a and reads replacements and own modules from the start (C4a tests make them with factories), so C4b adds writers only.

**New folder: `src/Forms`.** The project rule asks for approval of a new base folder. `Imports\Template` is about workbooks; resolution and owner content are not imports. Recommended: approve `src/Forms`. Alternative: `Support\`, which would grow by about twenty classes.

## 2. Abilities

All at owner scope, `Access::Change` unless stated. No new ability.

| Ability | Actions |
| --- | --- |
| `forms.manage` | `SetFormModules`, the replacement actions, own modules and questions, own choice lists, `SetOwnerLanguages` (no subject, owner named). `ResolveFormDefinition` and `ValidateFormDefinition` with `Access::View` |
| `ownerChoices.manage` | `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `HideChoice`, `UnhideChoice` |
| `texts.manage` | `SetOwnerText` |
| `templates.manage` | `SetDataMapping` (subject the template; platform scope for a shared template) |

D27–28: an admin who may view a team's form calls `ResolveFormDefinition` with a `forms.manage` View grant for that owner. Editing needs the Change grant. Nothing in the core treats an admin specially.

## 3. The owner mutation transaction

`Forms\OwnerContent::change(Form $form, string $reason, Closure $work): mixed` is the only way C4 writes owner content under a template.

1. Opens a transaction.
2. `TemplateLock::shared($template)`. An import waits for it or is waited for.
3. Locks the form row `FOR UPDATE` and re-reads it. Two requests for one form are serialised, so positions and name checks need no retry.
4. Runs `$work(OwnerChange $change)`. The closure calls `$change->made()` when it wrote something.
5. When a change was made, `MarkFormsStale::forForms([$form->id], $reason)`. A closure that wrote nothing marks nothing (no-op saves, L08, L75).

Only this form is marked: a list, a module and a text item belong to one template, and an owner has one form per template (D3, D6), so one owner's change can reach no other form (F35). `SetOwnerLanguages` is the exception: it is not under a template, takes no template lock, and marks every form of the owner.

New reasons on `MarkFormsStale`: `module_selection`, `module_replacement`, `owner_questions`, `owner_choices`, `hidden_choices`, `owner_text`, `owner_languages`, `data_mapping`.

`tests/Architecture/OwnerContentLockTest.php`: every class in a literal list of the C4 owner actions uses `Forms\OwnerContent`, and none of them calls `transaction(` itself. A new owner action must be added to the list; a test counts the actions that take a `Form` so an unlisted one fails.

**Refusals.** One exception, `Exceptions\OwnerContentRefused` (`reason()`, safe message from `odk-link::forms.refusals.{reason}`), for everything a user can cause. Programming errors are `InvalidArgumentException`.

## 4. Module selection (L51, F6)

`SetFormModules::handle(Actor $by, Form $form, array $selections): Form`. `$selections` is the whole form in order: `list<array{module: int, included: bool}>`.

- It must name every selection row of the form whose module is not retired, once. A retired module's row is not named and keeps its place relative to its predecessor. Anything else is `selection_incomplete` or `selection_unknown_module`.
- A mandatory template module (`is_optional = false`) cannot be left out: `module_mandatory`. An own module may be left out.
- Positions are rewritten 1..n in the given order. A row whose `included` and `position` are unchanged is not written. Nothing changed: nothing marked.
- It never adds a selection: `SyncFormWithTemplate` adds template modules and `CreateOwnerModule` adds own ones.

## 5. Choices (L06, L07, L08, L10, F19, F35)

| Action | Rules |
| --- | --- |
| `AddOwnerChoice(by, form, list, name, labels, filterKey = '', extra = [])` | The list is live and is the template's or the owner's own. On a template list `owners_may_add` must be on (`adding_not_allowed`). Name: 1–255 characters, no whitespace (`choice_name_invalid`). `(name, filterKey)` must be free among the owner's choices and the template's live choices of the list, hidden or not (`choice_name_taken`, D7). Appended after the owner's last choice. `labels` is `tag => text`; each is written as the owner's text |
| `UpdateOwnerChoice(by, form, choice, name, filterKey, extra)` | The owner's own choice only (`not_owner_choice`). Same name rules, excluding itself, so a save that keeps the name succeeds (L10). Unchanged values write nothing |
| `DeleteOwnerChoice(by, form, choice)` | The owner's own choice only. Its texts go first. Marks the form as an addition does (L75) |
| `HideChoice(by, form, choice)` | A live template choice (`not_template_choice`). `owners_may_hide` must be on (`hiding_not_allowed`). Already hidden: nothing written |
| `UnhideChoice(by, form, choice)` | Always allowed. Not hidden: nothing written |

- A hide is keyed by owner and choice id, so it applies wherever the list is used (a list exists once per template), to that owner only (L06), and to one `(name, filter)` only: `district/central` under one region can be hidden while the other stays (L07).
- **Permission turned off later** (left open by C3c): what the owner already added or hid stays in force. Adding and hiding are refused; updating, deleting and unhiding stay allowed.
- Labels are edited with `SetOwnerText`.

## 6. Languages and text (L40, L69, L71, L81, L86, F12, F33)

`SetOwnerLanguages::handle(Actor $by, Model&FormOwner $owner, array $languageIds): void`. Ordered, installed languages, no duplicates (`InvalidArgumentException`). Replaces the selection. An empty list returns the owner to the template's languages (A3). The same list in the same order writes nothing.

`SetOwnerText::handle(Actor $by, Form $form, SurveyRow|Choice $item, TextField $field, Language $language, ?string $text): ?Text`.

- The item is base content of the form's template or the owner's own. A closing row has no text (`InvalidArgumentException`).
- `null` removes the owner's text (back to the template's). `''` is the owner's explicit blank. Anything else is stored as given.
- `source_hash` is the SHA-256 of the **source text**: the template's text for the item and field in the same language, else in the template's default language (A4), else `null`.
- Same text and same hash: nothing written. Same text, different hash: the hash is updated (the user has seen the new source) and the form is **not** marked, because the resolved form did not change.

**Resolution (L40).** For an item, field and language: the owner's text in that language if a row exists, else the template's text in that language, else nothing. Never another language. Nothing is written by resolving.

**Staleness (L71).** Computed on read, never stored: an owner text is stale when its `source_hash` differs from the hash of the current source text. It does not depend on which was written first (F33), an identical re-import changes no template text and so flags nothing (F12), and stale text is still used.

**Effective languages (L86).** The owner's selection in its order. With none: the template's languages, which are the languages that hold template text on the template's live base content, default language first, the rest by tag. The form's default language is the template's when it is among them; otherwise the first effective language, with the warning `default_language_unavailable`.

**Privacy (L69, F13).** The resolver reads text with `owner_id IS NULL OR owner_id = ?`. No query in `Forms\` reads owner content without naming the owner.

## 7. Replacements, own modules and questions (L21, L24, L25, L50, L66, L78, F5) — C4b

**`Forms\ModuleContent`** is the wholesale content of one variant: `list<ModuleRow>` in order. A `ModuleRow` has `name`, `type`, the eleven expression columns, `extra`, `listName`, `attachmentName` and `texts` (`field => tag => text`). Closing rows are given as `end_group` / `end_repeat` rows and are named `__end:{opener}` when stored; `path` is derived by walking the rows. `ModuleContent::hash()` uses the recipe of `ParsedModule::hash()`, so content from a workbook, from the host and read back from storage are comparable.

`ModuleContent::problems()` returns every reason the content cannot be stored: no question (`replacement_empty`, L25), a bad or repeated name, unbalanced groups or repeats, an unknown language. A list that is neither the template's nor the owner's is `list_unknown`.

| Action | Rules |
| --- | --- |
| `CopyModuleForOwner(by, form, module, managedBy = Team)` | A live, replaceable template module (`module_not_replaceable`). Copies the template variant's live rows and template text into a variant of the owner; text is stored as the owner's with its `source_hash`. `base_content_hash` is the template variant's `content_hash`. The selection row is untouched, so the position is (L50). A replacement already exists: `replacement_exists` |
| `ReplaceModule(by, form, module, ModuleContent, managedBy = Host)` | The same module rule, or the owner's own module. Refused with every problem and nothing changed when the content has one (L25). Content whose hash equals the stored `content_hash`: nothing written, nothing marked, no event. Otherwise the rows are rewritten: rows matched by name keep their id (and so text written with `SetOwnerText` on a row that survives), the rest are inserted or deleted with their text |
| `ImportModuleReplacement(by, form, module, WorkbookUpload, managedBy = Host)` | Reads, parses and validates the workbook with the template workbook layer. Any error issue: `Exceptions\InvalidModuleWorkbook` carrying the issues. Uses the rows of the workbook's module with the target's key, or its only module. A list the template does not have is created as the owner's list with the workbook's choices; a list the template has is the template's, and the workbook's choices for it are ignored. Then `ReplaceModule` |
| `DiscardReplacement(by, form, module)` | Deletes the owner's variant of a template module, its rows and their text. The form resolves the template's content again. None exists: nothing written |
| `ConfirmReplacement(by, form, module)` | Sets `base_content_hash` to the template variant's current `content_hash`: the owner keeps its replacement over the changed base (D5). Not a change to the form: nothing marked |
| `CreateOwnerModule(by, form, key, label, ?after)` | Key: the question-name pattern, free among the owner's modules and the template's live modules (`module_key_taken`). Creates the module, its sole variant and an included selection after `$after` or at the end |
| `UpdateOwnerModule(by, form, module, label)` | Own module only |
| `DeleteOwnerModule(by, form, module)` | Own module only: text, rows, variant, selection, module |
| `AddOwnerQuestion(by, form, variant, QuestionData, ?afterRow)` | An owner's variant that is `managed_by = team` (`host_managed`). A question, not a structure row (`structure_row`). The name is free in the variant and in the form as it resolves now (`question_name_taken`). `path` is taken from the place it lands |
| `UpdateOwnerQuestion(by, form, row, QuestionData)` | Same rules. Unchanged: nothing written |
| `DeleteOwnerQuestion(by, form, row)` | Not the last question of a replacement (`replacement_empty`) |
| `CreateOwnerChoiceList(by, form, listName)` / `DeleteOwnerChoiceList(by, form, list)` | Name free among the owner's and the template's live lists. Deletion refused while a row uses it (`list_in_use`); its choices and their text go with it |

- Every write of a variant recomputes `content_hash` from the stored rows.
- A replacement is flagged when `base_content_hash` differs from the template variant's `content_hash` (D5, L24). An import never touches it (C3). The resolver reports `replacement_base_changed`; `DiscardReplacement` and `ConfirmReplacement` are the two answers.
- `Events\ModuleReplacementChanged` (after commit): form, module, owner, `created`, `changed` or `discarded`.
- Host-managed content is changed only through `ReplaceModule` and `ImportModuleReplacement`. The row actions refuse it whoever asks, which is what "read-only on screen" needs from the core.

`SetDataMapping::handle(Actor $by, Template $template, string $path, DataTable $table): DataMapping` (M1).

- `$path` is `''` or the path of a repeat in the template's live base content (`mapping_path_unknown`).
- The table is shared, or the template's owner's for a private template (`mapping_table_not_permitted`).
- A live base question that would land in the table with a variable of the same name and another type: `variable_type_conflict`, nothing changed.
- Writes the mapping with `is_override = true`. The table left behind is removed with its shared variables when nothing maps to it, it holds no record and no owner has a variable in it (the C3b rule for a removed repeat).
- Marks every form of the template (`data_mapping`). Unchanged target: nothing written.
- Variables in the new table are not created here: the resolver describes them as missing and the build creates them (design 5.5, A8). An owner's explicit mapping for its own repeat is not shipped; the build gives it a default table (C6).

## 8. Resolution and validation

`Forms\FormResolver::resolve(Form $form): FormDefinition` is the single read for preview, validation, translation and build. It authorises nothing (like `FormCreator`); `Actions\ResolveFormDefinition` and `Actions\ValidateFormDefinition` do (`forms.manage`, View). It writes nothing and takes no lock. Its query count does not depend on the number of rows, choices or texts (asserted).

`FormDefinition` (all `final readonly`, `toArray()` for the manifest of C6):

| Part | Content |
| --- | --- |
| Identity | Form, owner, template and current revision ids, title, Central form id |
| `languages`, `defaultLanguage` | Ordered `ResolvedLanguage` (id, tag, name) |
| `settings` | The template's settings with the form's title and id. `instance_name` is kept only when every `${name}` in it is a question of the form (design 5.4) |
| `modules` | The included, live modules in form order: key, label, source (`template`, `replacement`, `own`), `managedBy`, `baseChanged`, variant id |
| `rows` | Every live row of those variants in order: ids, module key, name, type, base type, path, columns, extra, list name, attachment name, `texts[field][tag] => ResolvedText(text, origin, stale)` |
| `lists` | Each list a row or a choice-list attachment uses, once: the template's live choices in template order without the owner's hidden ones, then the owner's in its order. Each choice has its `filterKey`, extra fields and texts. `hidden` names what was left out, for the manifest |
| `attachments` | Each file name a row or a media text refers to, once: the definition's source, and whether it can be supplied (`file` with a stored file, `choice_list` with a live list). `entity_list` is reported as it is; C6 and C8 decide delivery |
| `mappings` | For the root and each repeat of the form: the data table (owner's mapping, else the template's, else none), and for each answer-holding question the variable it lands in or `missing` |

Module choice: a replacement is used only when the module is replaceable (L21); otherwise the template's variant. A retired module, a retired row and a retired choice are skipped. A live row that uses a retired list still gets that list's choices (C3 retired them together for this).

`Forms\FormValidator::validate(FormDefinition): FormValidation` returns every problem at once. `blocking()` is what C6 refuses to build on.

| Code | Level | When |
| --- | --- | --- |
| `form_empty` | Blocking | No question in the form |
| `duplicate_question_name` | Blocking | One name in two rows of the form, with the modules (L66) |
| `owner_collision` | Blocking | Each `OwnerCollisions::of($template, $ownerId)` |
| `label_missing` | Blocking | A choice, or a row of a type that takes a label, with no label in a language of the form; a row with a hint and no label anywhere is exempt as at import. One problem per item with its languages (L81) |
| `choice_list_missing`, `choice_list_empty` | Blocking | A select whose list is not resolvable, or has no choice left |
| `unknown_reference` | Blocking | A `${name}` in an expression column or a text that is not a question of the form |
| `attachment_missing` | Blocking | A referenced file with no definition, or a `file` definition with no stored file |
| `attachment_source_unavailable` | Blocking | Added in C6a, reported by the build's `AttachmentCollector`: a referenced file whose source is an entity list, which cannot be delivered until C8 |
| `choice_list_csv_invalid` | Blocking | Added in C6a, reported by the build's `AttachmentCollector`: the table a host's `ChoiceListCsvProvider` returned for a choice-list file has no `name` heading, a blank or repeated heading, a row of another width or a cell that is not text |
| `mapping_missing`, `mapping_table_not_permitted`, `variable_type_conflict` | Blocking | No table for the root; a table private to another owner; a question whose variable exists with another type |
| `replacement_base_changed` | Warning | D5 |
| `text_stale` | Warning | One per module or list with the count |
| `default_language_unavailable`, `instance_name_dropped`, `module_empty`, `uses_retired_list` | Warning | As named |

A missing table for an owner's own repeat and a missing variable are not problems: they are described in `mappings` for the build to create.

## 9. Schema fit

| Design says | Built schema | How C4 carries it |
| --- | --- | --- |
| "Use the template languages if none are chosen" | No table of a template's languages | Derived from template text, default first, then by tag |
| "Flag a changed base by hash" | `base_content_hash` | Compared on read; `ConfirmReplacement` moves it |
| "Host-managed ones are read-only on screen" | `managed_by` | Row actions refuse `host` |
| Stale text | `source_hash` | Compared on read |
| "Report missing required labels" | Nothing stored | Validator |
| Owner content needs the owner's form | No foreign key | Every action takes the form |

## 10. Test plan

- **Per action**: one `expectGuarded()`; its rules; "another owner's row is refused"; "a no-op writes nothing and marks nothing"; "a change marks this form and no other" (a second team with a form of the same template is in every arrangement).
- **`OwnerMutationsTest`**: a dataset of every mutation, asserting the ownership and staleness rules uniformly (Part C proof: "test ownership and staleness on every mutation").
- **Resolver**: module choice (L21, the two restored `XlsformSyncWithTemplateTest` cases), choice order and hides (L06, L07, F19), text precedence and no borrowing (L40), staleness in both creation orders and after an identical re-import (L71, F12, F33), languages (L86), privacy between two owners (L69, F13), attachments, `instance_name`, mappings, query count.
- **Validator**: one test per code.
- **Scenario** (C4b, `tests/Unit/Scenarios/FormResolutionScenarioTest.php`): two owners on `template-v1`; one replaces a module, reorders, hides and restores choices and adds its own questions; import `template-v2`; both definitions are checked, then an inactive owner, a duplicate name, a missing label, a stale translation and a no-op save.
- **Concurrency**: an owner mutation waits for an import and the reverse, with `TwoConnections`.
- **Restored skips**: the two `restoreIn('C4', …)` files.
- **Reference app**: one feature test that adapts a seeded team's form through the actions and resolves it.

## 11. Open questions

Each has a default, so nothing blocks implementation.

| # | Question | Default taken | Alternative |
| --- | --- | --- | --- |
| 1 | New folder `src/Forms` | Use it | `Support\` |
| 2 | `ConfirmReplacement` is not in the design's action list | Ship it: without it a kept replacement is flagged for ever | Re-copy to clear the flag, losing the edits |
| 3 | An owner's explicit mapping for its own repeat | Not shipped; the build creates a default table | `SetDataMapping(…, ?Form $for)` |
| 4 | Row actions on a replacement that has groups | Questions only; structure changes go through `ReplaceModule` | Structure rows through the row actions, with balance checks on every edit |
| 5 | Owner choices on a list whose permission was turned off | Kept and still editable; no new ones | Hide them from the form until the permission returns |
| 6 | Label rule | A label in every language of the form for a choice and for a row of a labelled type; a hint-only row is exempt | Require a label on every row whatever its hint |

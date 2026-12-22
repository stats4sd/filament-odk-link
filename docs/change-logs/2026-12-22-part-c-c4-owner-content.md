# Part C, C4: owner content, form resolution and validation

Implements [C4 of the Part C plan](../plans/2026-12-01-part-c-redesign.md#c4-owner-actions-and-form-resolution) under [its implementation design](../plans/2026-12-22-part-c-c4-implementation.md). Two stacked PRs: `part-c/c4a-owner-content` and `part-c/c4b-modules-and-mappings`.

## Outcome

An owner can adapt its form of a template: choose and order modules, replace a replaceable module, add modules, questions and choice lists of its own, add and hide choices, choose languages and reword text. The package can say exactly what a form contains and why it cannot be built. Nothing is built or deployed yet and Central is never called: that is C5 and C6.

| Suite | Before C4 | After C4a | After C4b |
| --- | --- | --- | --- |
| Core | 1,698 passed, 78 skipped | 1,943 passed, 78 skipped | 2,252 passed, 75 skipped |
| Filament | 25 passed, 1 skipped | 25, 1 | 25, 1 |
| Reference | 177 passed, 7 skipped | 177, 7 | 178, 7 |

PHPStan passes with an empty baseline. Pint passes. No migration was added. No `restore in C4` skip remains.

## C4a: owner content, resolution, validation

- `Forms\OwnerContent::change()` is the one transaction every owner change runs in: template shared lock, form row lock, and a stale mark only when something was written. `OwnerChange` re-reads every row the caller hands in and refuses one of another template or owner (F5, F35).
- Actions: `SetFormModules` (L51), `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `HideChoice`, `UnhideChoice` (L06–L08, L10), `SetOwnerLanguages` (L69, L86), `SetOwnerText` (L40, L71).
- An owner's text records the hash of the template text it was written against. Staleness is decided on read, so it does not depend on which was written first (F12, F33). Stale text is still used.
- `Forms\FormResolver` returns a `FormDefinition`: languages, modules, rows, lists, text with origin and staleness, settings, attachments, data mappings. Read-only; query count independent of form size.
- `Forms\FormValidator` returns blocking problems and warnings (`ProblemCode`): duplicate question names across the form (L66), every missing label in every chosen language (L81), missing lists, unknown references, missing attachments and mappings, variable type conflicts; warnings for a replacement whose base changed, stale text and others.
- `ResolveFormDefinition` and `ValidateFormDefinition` are the guarded entry points (`forms.manage`, view).
- Found and fixed: `->map(intval(...))` on a collection, in C3 and C4a code, read the key as the number base and turned every id after the first into the wrong number (`SetModuleSettings`, `DatabaseFormModuleSynchroniser`, `FormResolver`, `SetOwnerLanguages`); `tests/ArchTest.php` now forbids the pattern.
- Found by the tests and fixed: `UpdateOwnerChoice` saw unchanged extra columns as a change (MySQL reorders JSON keys); the plural sentence of `text_stale` was rendered with both alternatives.

## C4b: replacements, own modules, questions, lists, data mapping

- `Forms\ModuleContent` is a module's whole content as a value, comparable by hash with a workbook's module and a stored variant. `Forms\ModuleContentStore` reads and writes it: rows matched by name keep their id and text, nothing is written for what is already there. Whole content given by a host does not remove wording the owner's users wrote on a row that stays; `UpdateOwnerQuestion` sets one question's text exactly.
- Replacements: `CopyModuleForOwner` (L50), `ReplaceModule`, `ImportModuleReplacement`, `DiscardReplacement`, `ConfirmReplacement` (L21, L24, L25). Content with a fault is refused with every fault and nothing changed. A replacement is flagged when the template's content has changed since it was made; an import never touches it.
- Own content: `CreateOwnerModule`, `UpdateOwnerModule`, `DeleteOwnerModule`, `AddOwnerQuestion`, `UpdateOwnerQuestion`, `DeleteOwnerQuestion`, `CreateOwnerChoiceList`, `DeleteOwnerChoiceList` (L78). Host-managed content refuses the question actions.
- `Events\ModuleReplacementChanged` after commit.
- `SetDataMapping` (M1): an administrator sends a template's top level or a repeat to a chosen data table; the default table left behind is removed when nothing can reach it.
- The three `restore in C4` tests are re-pointed at the new actions. `Unit/Scenarios/FormResolutionScenarioTest` runs two teams through an adaptation and a template replacement.
- The requirements ledger names the passing test for each of the seventeen C4 rows.

## Decisions taken during implementation

These had a default in section 11 of the design and were not blocking. Each can be revisited.

- New folder `src/Forms`.
- `ConfirmReplacement` exists, so a replacement kept over a changed base stops being flagged.
- An owner's explicit data mapping for its own repeat is not shipped; the build (C6) gives it a default table.
- Question actions add, change and remove questions only. Groups and repeats change by replacing the module's whole content.
- Owner choices on a list whose "owners may add" permission is later turned off are kept and stay editable; only adding is refused.
- A hint-only row needs no label.

## Left for later milestones

- Building a workbook from the definition, creating an owner's data structures, freezing mappings and clearing the stale mark: C6.
- The translation file round trip: C7. Entity lists as attachments: C8.
- Screens: step 7.

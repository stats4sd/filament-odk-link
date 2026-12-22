# Part C, milestone C2: implementation design

**Status**: Completed

Change logs: [C2a](../change-logs/2026-12-21-part-c-c2a-schema-and-models.md), [C2b](../change-logs/2026-12-21-part-c-c2b-host-api.md), [C2c](../change-logs/2026-12-21-part-c-c2c-operations.md). Each lists where the implementation differs from this document.

Implementation design for [C2 of the Part C plan](2026-12-01-part-c-redesign.md#c2-fresh-schema-contracts-permissions-and-operations). It turns [sections 1–3 of the target design](2026-11-27-target-design.md#2-schema) into columns, signatures and tests. Acceptance is in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) (L53, L54, L74, L82, L83, L84). The findings it closes are in the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md). The [HTML decision record](../ODK%20Link%20Target%20Design.html#data-model) supplied column hints; where it differs from the target design the target design wins ([section 9](#9-conflicts-between-the-html-record-and-the-target-design)).

Where this document says "addition", the column is not in the design's table list and is justified in [section 2.9](#29-additions-beyond-the-designs-column-list). No table is added beyond the 27.

## 1. Delivery

Three stacked PRs. Each keeps all three suites green on MySQL and the reference app bootable.

| PR | Contents | Ends with |
| --- | --- | --- |
| C2a | 28 migrations, 27 models, factories, morph aliases, `OwnerColumns` and `HostTables` helpers, schema tests. Removal of every class bound to the old schema in all three projects. Slimmed `FormOwner` and `SubmissionProcessor` signatures (see the note below) | Empty but bootable packages on the new schema |
| C2b | Boot validation, `odk-link:check`, authoriser and `AccessGate`, language installer, private disk, download route, final config and command list | A host with only documented setup boots and is denied everything by default |
| C2c | `Operations` service, `OperationJob`, expiry sweeper, failure events and notifications, redaction, deletion guards and `deletionImpact()` | The API in [section 5.8](#58-php-api-for-c3c10) is callable by C3 |

**Ordering correction to the coordinator's split.** The current `FormOwner` contract and `SubmissionProcessor::process(Submission)` import models that C2a deletes. Their new signatures ([section 4.1](#41-contracts)) must therefore land in C2a, not C2b. C2b adds only the validation of them. `CurrentOwnerResolver`, `CurrentOwner` and `NullCurrentOwnerResolver` are deleted in C2a (no ambient tenant).

### State of the three projects after C2a

| Project | Boots | Registers | Notes |
| --- | --- | --- | --- |
| Core | Provider, config, 28 publishable migrations, morph aliases, container bindings for the remaining contracts | No routes, no event listeners, no commands other than `odk-link:install` | `OdkLinkEventServiceProvider` and the media-added listener are deleted. Transport code is kept only where it takes scalars and imports no removed model; everything else is deleted and rebuilt in C5. `tests/Support/FakeOdkCentral.php` and its fixtures stay |
| Filament | `OdkLinkAdmin` plugin with an explicit, empty resource list (no directory discovery) | `OdkUrlAlertWidget` only if it reads config alone, else nothing | The C1 "executed Filament action" proof moves to a test-only fixture resource under `tests/Fixtures` over `Language`, so the harness proof survives without shipping UI |
| Reference | Both panels load. `Team` implements the new `FormOwner`. No `Model::unguard()` | Admin panel with the empty plugin, team panel | Old published `2026_09_08_*` and `2026_11_23_*` package migrations deleted. Spatie's media migration and the 28 new ones published. `OdkLinkSeeder` seeds nothing in C2a and calls `odk-link:install-languages` from C2b. `ReferenceUsersSeeder` keeps the two teams and four permission profiles from C1 |

Removal principles for C2a (the inventory agent classifies files):

- Delete, do not adapt: anything importing `Models\OdkLink\*`, `Platform`, `Country`, `Region`, `Continent`, locale models, `HasXlsforms`, `HasOdkCentralAccount`, `OdkUserService`, the `processing` concerns, old jobs, imports, exports, events and listeners.
- A test of behaviour a later milestone must restore is kept as a skipped expectation naming its finding or ledger id and restoration milestone, through one helper so the list can be searched per milestone. Its setup moves out of `beforeEach` into the test body, because Pest runs `beforeEach` for skipped tests.
- Nine core test files whose subject is removed by decision, with no behaviour to restore, are deleted in their own commit (approved 2026-12-21). The change log lists them with reasons.
- Every removed public class, config key, command and route is listed in `packages/odk-link-core/UPGRADING.md`.

## 2. Schema

### 2.1 Conventions

- Engine InnoDB, charset `utf8mb4`, the connection's default collation except where a column says `bin`.
- Every table has `id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY` and `created_at`, `updated_at` (`TIMESTAMP NULL`). These are omitted from the tables below.
- Domain times are `DATETIME` (not `TIMESTAMP`: no 2038 limit, no session time zone conversion). Central times are `DATETIME(3)`.
- Enumerations are `VARCHAR` backed by PHP enums, not MySQL `ENUM`.
- `bin` means `->collation('utf8mb4_bin')`. Used on every identifier that ODK treats as case-sensitive (question names, choice names, list names, module keys, paths, Central ids). Without it `Yes` and `yes` collide in a unique key and match in a lookup. Writers trim identifiers; `utf8mb4_bin` is PAD SPACE.
- JSON columns are `NOT NULL` with no database default (MySQL allows only expression defaults). The model's `$attributes` supplies `'[]'` or `'{}'`; raw inserts supply it explicitly.
- **MySQL reorders JSON object keys and drops duplicates.** Anything whose order matters is stored as an array of pairs, never as an object. Hashes are computed from the canonical PHP structure before it is written, never from a value read back.
- `Fill` column: `Y` = in the model's `$fillable`. `N` = written only by explicit assignment inside a named service. `G` = generated, never written.
- Reserved words used as column names (`key`, `values`, `default`, `required`, `trigger`, `constraint`, `schema`): always go through the query builder, which quotes them. Backtick them in any raw SQL.

### 2.2 Owner columns

Two shapes, produced by one helper so they cannot drift.

```php
namespace Stats4sd\OdkLink\Core\Database;

final class OwnerColumns
{
    /** Nullable owner plus generated owner_key. For shared-or-owned tables. */
    public static function sharedOrOwned(Blueprint $table): void;

    /** NOT NULL owner. For owner-only tables. */
    public static function required(Blueprint $table): void;
}
```

`sharedOrOwned` emits:

```php
$table->unsignedBigInteger('owner_id')->nullable();
$table->unsignedBigInteger('owner_key')->storedAs('coalesce(`owner_id`, 0)')->nullable(false);
$table->foreign('owner_id')->references(HostTables::ownerKeyName())->on(HostTables::ownerTable())->restrictOnDelete();
```

MySQL specifics:

- `->nullable(false)` is required. Laravel's MySQL grammar omits `NOT NULL` on a generated column unless `nullable` is exactly `false`. The schema test asserts `GENERATED ALWAYS AS (coalesce(...)) STORED NOT NULL` from `SHOW CREATE TABLE`.
- MySQL refuses `CASCADE`, `SET NULL` and `SET DEFAULT` (on update or delete) for a foreign key on the base column of a stored generated column. The owner foreign key on every shared-or-owned table can therefore only be `RESTRICT`. This is the design rule "never promote private rows to shared by nulling an owner" enforced by the engine. Never add `cascadeOnUpdate()` to it.
- A unique key containing a nullable column does not prevent duplicates (NULLs are distinct). Natural keys therefore use `owner_key`, never `owner_id`, and `filter_key` and `path` are `NOT NULL DEFAULT ''`.
- Zero is reserved. Boot validation requires an integer, incrementing owner key ([section 4.3](#43-boot-validation)).

Meaning of an empty owner:

- On a **top-level** table (`odk_templates`, `odk_data_tables`, `odk_entity_lists`, `odk_projects`): shared with every owner.
- On a **child** table: "belongs to the parent's own definition". A module with no owner inside a private template is private. Visibility is always decided at the top-level ancestor. No query may treat `owner_id IS NULL` on a child as "shared" without checking the ancestor. Only `Template`, `DataTable` and `EntityList` carry a `visibleTo($owner)` scope.
- Structures created by importing a private template (data tables) take the template's owner, because they have no template parent to inherit from.

`owner_id` is write-once on every model (see [section 3.1](#31-rules-for-all-models)).

### 2.3 Host tables at migration time

```php
namespace Stats4sd\OdkLink\Core\Database;

final class HostTables
{
    public static function ownerTable(): string;
    public static function ownerKeyName(): string;
    public static function userTable(): string;
    public static function userKeyName(): string;
}
```

- Resolved from `odk-link.models.form_owner` and `odk-link.models.user_model` by instantiating the configured class and reading `getTable()` and `getKeyName()`.
- Called only from `up()`. No `down()` touches config or host tables: dropping a table drops its foreign keys. This is what makes rollback independent of host configuration (F39).
- Each failure throws `Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured` before any table is created by that migration:

| Condition | Message |
| --- | --- |
| Config value empty | `odk-link.models.form_owner is not set. Set ODK_FORM_OWNER_MODEL to your owner model (for example your Team model) before running the odk-link migrations.` |
| Class missing or not an Eloquent model | `odk-link.models.form_owner [X] is not an Eloquent model class.` |
| Host table missing | `The owner table [teams] does not exist. Run the migration that creates it before the odk-link migrations.` |
| Key column not `BIGINT UNSIGNED` | `The owner key [teams.id] must be an unsigned big integer; found [char(36)]. ODK Link reserves owner key 0 for shared rows and does not support UUID or ULID owner keys.` |

The same four messages exist for `user_model` with `ODK_USER_MODEL` and the users table. The key type is read with `Schema::getColumns()`. The user key message omits the sentence about reserving key 0, which applies to owners only. Messages never contain an `App\` class name: the shipping-boundary architecture test forbids that string in `src/`.

`odk_operations.owner_id` and `odk_entities.owner_id` are nullable owners with no `owner_key`. They fit neither `OwnerColumns` shape and are written inline with `HostTables` and `restrictOnDelete()`.

Larastan reads migrations statically and does not follow `OwnerColumns`, so it cannot see `owner_id` or `owner_key` on the tables that use the helper. Their models declare both with `@property` docblocks. The helper stays the single definition of the columns.

### 2.4 Foreign key policy

Default is `RESTRICT`. The exceptions are exhaustive:

| Action | Columns | Why |
| --- | --- | --- |
| `CASCADE` | `odk_template_revisions.template_id`, `odk_template_attachments.template_id`, `odk_survey_rows.module_variant_id`, `odk_form_modules.form_id`, `odk_app_user_forms.app_user_id`, `odk_app_user_forms.form_id`, `odk_submission_attachments.submission_id`, `odk_records.submission_id`, `odk_records.parent_id` | The child has no owner column and no meaning without the parent |
| `SET NULL` | every `created_by` and `requested_by` (host users), `odk_entities.submission_id`, `odk_variables.choice_list_id`, `odk_operations.parent_id` | History outlives the user. Adopted entities outlive their submission. Removing a current choice list leaves variables readable |
| `RESTRICT` | everything else, including every owner foreign key | See below |

How this meets the design's deletion rules:

| Rule | Mechanism |
| --- | --- |
| Never promote private rows to shared by nulling an owner | Owner keys are `RESTRICT` everywhere; MySQL forbids anything else where `owner_key` exists |
| Protect owner content even through parent deletion | Every table that can hold a row with a different owner from its parent (`odk_modules`, `odk_module_variants`, `odk_choice_lists`, `odk_choices`, `odk_hidden_choices`, `odk_data_mappings`, `odk_variables`, `odk_entities`) references the parent with `RESTRICT`. Polymorphic children (`odk_texts`, media, operations) have no foreign key and are protected by the delete actions and an orphan test |
| Refuse template deletion while forms exist | `odk_forms.template_id` `RESTRICT` plus the deletion guard |
| Refuse form deletion while it has submissions | `odk_submissions.form_id` `RESTRICT` plus the guard |
| Keep adopted entities independently of their source submission | `odk_entities.submission_id` `SET NULL` |
| Deletion on Central removes the local submission, files and records | `CASCADE` from the submission to attachments and records. Media rows are polymorphic, so the C9 removal action deletes media first, then the submission |
| Team deletion must not cascade (F36) | No cascade from any owner key |

Consequence: a host cannot delete an owner that has any ODK Link row, including operation history. See [open question 4](#8-open-questions-and-risks).

### 2.5 Migration files

In `packages/odk-link-core/database/migrations`, registered in this order in `getMigrations()`. All 35 existing files are deleted, including `0000_create_media_table` and `035_rename_odk_link_class_names`.

| File | Depends on |
| --- | --- |
| `001_create_odk_languages_table` | — |
| `002_create_odk_templates_table` | host owner, languages |
| `003_create_odk_template_revisions_table` | templates, host users |
| `004_create_odk_modules_table` | templates, host owner |
| `005_create_odk_module_variants_table` | modules, host owner |
| `006_create_odk_choice_lists_table` | templates, host owner |
| `007_create_odk_choices_table` | choice lists, host owner |
| `008_create_odk_hidden_choices_table` | choices, host owner |
| `009_create_odk_entity_lists_table` | host owner |
| `010_create_odk_template_attachments_table` | templates, choice lists |
| `011_create_odk_survey_rows_table` | module variants, choice lists |
| `012_create_odk_owner_languages_table` | languages, host owner |
| `013_create_odk_texts_table` | languages, host owner |
| `014_create_odk_forms_table` | templates, host owner |
| `015_create_odk_form_modules_table` | forms, modules |
| `016_create_odk_form_builds_table` | forms, template revisions, host users |
| `017_create_odk_projects_table` | host owner |
| `018_create_odk_app_users_table` | projects |
| `019_create_odk_app_user_forms_table` | app users, forms |
| `020_create_odk_operations_table` | host owner, host users |
| `021_create_odk_submissions_table` | forms, form builds |
| `022_create_odk_submission_attachments_table` | submissions |
| `023_create_odk_data_tables_table` | host owner |
| `024_create_odk_data_mappings_table` | templates, data tables, host owner |
| `025_create_odk_variables_table` | data tables, choice lists, host owner |
| `026_create_odk_records_table` | submissions, data tables, host owner |
| `027_create_odk_entities_table` | entity lists, submissions, host owner |
| `028_add_odk_cyclic_references` | templates, template revisions, forms, form builds |

- `028` adds the three pointer columns **and** their foreign keys: `odk_templates.current_revision_id`, `odk_forms.draft_build_id`, `odk_forms.published_build_id`. Its `down()` drops the foreign keys, then the columns. Rollback runs it first, so every later `down()` is a plain `Schema::dropIfExists()` of exactly the table its `up()` created. One table per file, so "drops the wrong table" (F39) cannot recur without failing the round-trip test.
- Deleting a template that points at a current revision is refused by MySQL (error 1451): the cascade to `odk_template_revisions` is blocked by the template's own `current_revision_id`. `DeleteTemplate` (C2c) nulls the pointer first.
- A fresh host must create its owner and user tables before `002`. The reference app already orders `teams` first.
- MySQL limits identifiers to 64 characters. Under Laravel's default naming the longest is `odk_texts_item_type_item_id_field_language_id_owner_key_unique` (62), then the `odk_choices` natural key (59). Give those two explicit short names (`odk_texts_natural_unique`, `odk_choices_natural_unique`) so a later column rename cannot push them over. The schema contract test asserts every index and constraint name is at most 64 characters.

**The media table.** The core stops shipping a `media` migration.

- The table belongs to spatie/laravel-medialibrary, not to this package. A host that already uses the media library (any Filament host with the Spatie upload plugin) has it, and a second `create media` migration fails on a fresh install.
- Shipping a copy also freezes the column list at whatever version was copied.
- New precondition, documented and checked by `odk-link:check`: `The media table is missing. Run: php artisan vendor:publish --tag=medialibrary-migrations && php artisan migrate`.
- `odk-link:install` publishes that tag when the table and a published migration are both absent.
- Each package's tests add `tests/Database/migrations/0003_create_media_table.php` copied from Spatie's stub. The reference app replaces its published `0000_create_media_table` copy with Spatie's own published file.
- Package media rows use morph aliases in `media.model_type` ([section 3.2](#32-morph-aliases)).

### 2.6 Key length

InnoDB's limit is 3,072 bytes per index and `utf8mb4` costs 4 bytes per character. The widest keys:

| Key | Bytes |
| --- | --- |
| `odk_choices (choice_list_id, owner_key, name, filter_key)` | 8 + 8 + 1,020 + 1,020 = 2,056 |
| `odk_data_mappings (template_id, owner_key, path)` | 8 + 8 + 2,000 = 2,016 |
| `odk_records (submission_id, source_path)` | 8 + 2,000 = 2,008 |
| `odk_texts (item_type, item_id, field, language_id, owner_key)` | 128 + 8 + 128 + 8 + 8 = 280 |
| `odk_survey_rows (module_variant_id, name)` | 8 + 1,020 = 1,028 |

Do not widen `name`, `filter_key`, `path` or `source_path` without rechecking. Import (C3) refuses a path longer than 500 characters or a name longer than 255 with a named error instead of truncating.

### 2.7 Tables

#### Questionnaire and choices

**`odk_templates`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id` | bigint unsigned | yes | NULL | Y | Host owner, `RESTRICT`. NULL = shared |
| `owner_key` | bigint unsigned | no | generated | G | |
| `title` | varchar(255) | no | — | Y | |
| `settings` | json | no | — | Y | Object: settings-sheet header to string value (`instance_name`, `style`, …). Values are strings, never cast |
| `default_language_id` | bigint unsigned | yes | NULL | Y | `odk_languages`, `RESTRICT` |
| `central_form_id` | varchar(64) bin | no | — | Y | xmlFormId of the test copy in the platform project. Assigned once at creation, independent of title |
| `withdrawn_at` | datetime | yes | NULL | Y | |
| `current_revision_id` | bigint unsigned | yes | NULL | N | Added by `028`. `odk_template_revisions`, `RESTRICT`. Written only by the import |

Unique: `(central_form_id)`. Index: `(owner_key)`.

**`odk_template_revisions`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `number` | int unsigned | no | — | Y | 1-based per template |
| `checksum` | char(64) | no | — | Y | SHA-256 of the uploaded bytes |
| `original_filename` | varchar(255) | no | — | Y | Addition |
| `created_by` | bigint unsigned | yes | NULL | Y | Host user, `SET NULL` |
| `imported_at` | datetime | yes | NULL | N | Empty until the import succeeds. The operation holds the outcome |

Unique: `(template_id, number)`. Index: `(template_id, checksum)` for "identical upload adds history only". Media collection `workbook` (single file).

**`odk_modules`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | NULL = template module; owner = that team's own module |
| `key` | varchar(100) bin | no | — | Y | Workbook `module` value |
| `label` | varchar(255) | no | — | Y | |
| `position` | int unsigned | no | 0 | Y | |
| `is_optional` | tinyint(1) | no | 0 | Y | Admin screen only (A1) |
| `is_replaceable` | tinyint(1) | no | 0 | Y | Admin screen only (A1) |
| `retired_at` | datetime | yes | NULL | Y | |

Unique: `(template_id, owner_key, key)`. Index: `(template_id, position)`.

**`odk_module_variants`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `module_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | NULL = template content |
| `managed_by` | varchar(8) | yes | NULL | Y | `host` or `team`. NULL on template content |
| `content_hash` | char(64) | yes | NULL | Y | |
| `base_content_hash` | char(64) | yes | NULL | Y | Replacements only |

Unique: `(module_id, owner_key)`.

**`odk_survey_rows`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `module_variant_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `name` | varchar(255) bin | no | — | Y | Closing rows get the internal name `__end:{opener name}` (a colon cannot occur in an XLSForm name) |
| `type` | varchar(255) | no | — | Y | The type cell as authored |
| `position` | int unsigned | no | — | Y | Within the variant |
| `path` | varchar(500) bin | no | `''` | Y | Enclosing groups and repeats, for example `/household/members` |
| `choice_list_id` | bigint unsigned | yes | NULL | Y | `odk_choice_lists`, `RESTRICT` |
| `attachment_name` | varchar(255) bin | yes | NULL | Y | By name, no foreign key: a row may name a file whose source is linked later (build precondition) |
| `relevant`, `constraint`, `calculation`, `required`, `read_only`, `default`, `repeat_count`, `appearance`, `parameters`, `choice_filter`, `trigger` | text | yes | NULL | Y | Stored exactly as authored. `'0'` stays `'0'`, an expression in `required` stays an expression |
| `extra` | json | no | — | Y | Array of `{"header": "bind::odk:length", "value": "…"}` in workbook column order |
| `retired_at` | datetime | yes | NULL | Y | Addition |

Unique: `(module_variant_id, name)`. Index: `(module_variant_id, position)`, `(choice_list_id)`.

**`odk_template_attachments`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `name` | varchar(255) bin | no | — | Y | File name the question uses |
| `source` | varchar(16) | no | — | Y | `file`, `choice_list` or `entity_list` |
| `choice_list_id` | bigint unsigned | yes | NULL | Y | `RESTRICT`. Set when `source = choice_list` |
| `entity_list_name` | varchar(255) bin | yes | NULL | Y | Set when `source = entity_list`. Resolved at build time to the requesting owner's list, else the shared list ([open question 9](#8-open-questions-and-risks)) |

Unique: `(template_id, name)`. Media collection `file` (single file) when `source = file`.

**`odk_choice_lists`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | NULL normally. Owner for a list used only by that team's own questions |
| `list_name` | varchar(255) bin | no | — | Y | |
| `owners_may_add` | tinyint(1) | no | 0 | Y | A2 |
| `owners_may_hide` | tinyint(1) | no | 0 | Y | A2 |
| `extra_fields` | json | no | — | Y | Array of extra column headers in workbook order |
| `retired_at` | datetime | yes | NULL | Y | Addition |

Unique: `(template_id, owner_key, list_name)`. This key is what keeps same-named lists in two templates independent (D6).

**`odk_choices`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `choice_list_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | NULL = template choice |
| `name` | varchar(255) bin | no | — | Y | |
| `filter_key` | varchar(255) bin | no | `''` | Y | Never NULL: NULL would defeat the unique key |
| `position` | int unsigned | no | 0 | Y | |
| `extra` | json | no | — | Y | Array of `{"header", "value"}` for the list's extra fields |
| `retired_at` | datetime | yes | NULL | Y | Addition |

Unique: `(choice_list_id, owner_key, name, filter_key)`. Index: `(choice_list_id, position)`.

**`odk_hidden_choices`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `choice_id` | bigint unsigned | no | — | Y | `RESTRICT` |

Unique: `(owner_id, choice_id)`. Index: `(choice_id)`.

#### Languages, forms and builds

**`odk_languages`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `tag` | varchar(35) | no | — | Y | BCP 47, canonical case (`fr-SN`). Default (case-insensitive) collation on purpose |
| `name` | varchar(255) | no | — | Y | |

Unique: `(tag)`.

**`odk_owner_languages`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `language_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `position` | int unsigned | no | 0 | Y | |

Unique: `(owner_id, language_id)` (closes the doubled pivot in F23). Index: `(owner_id, position)`.

**`odk_texts`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `item_type` | varchar(32) | no | — | Y | `odk_survey_row` or `odk_choice` |
| `item_id` | bigint unsigned | no | — | Y | No foreign key (polymorphic) |
| `field` | varchar(32) | no | — | Y | `TextField` enum: `label`, `hint`, `guidance_hint`, `constraint_message`, `required_message`, `image`, `audio`, `video`, `big_image` |
| `language_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | NULL = template text |
| `text` | text | no | — | Y | Empty string allowed (an explicit blank) |
| `source_hash` | char(64) | yes | NULL | Y | Owner text only |

Unique: `(item_type, item_id, field, language_id, owner_key)`. Index: `(owner_id)`, `(language_id)`.

**`odk_forms`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `title` | varchar(255) | no | — | Y | |
| `central_form_id` | varchar(64) bin | no | — | Y | Stable xmlFormId in the owner's project |
| `stale_since` | datetime | yes | NULL | N | Written only by `MarkFormsStale` and the build snapshot |
| `stale_reason` | varchar(64) | yes | NULL | N | |
| `last_polled_at` | datetime | yes | NULL | N | |
| `closed_at` | datetime | yes | NULL | N | |
| `draft_build_id` | bigint unsigned | yes | NULL | N | Added by `028`. `odk_form_builds`, `RESTRICT` |
| `published_build_id` | bigint unsigned | yes | NULL | N | Added by `028`. `odk_form_builds`, `RESTRICT` |

Unique: `(template_id, owner_id)` (D3: one form per owner per template), `(owner_id, central_form_id)`.

**`odk_form_modules`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `form_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `module_id` | bigint unsigned | no | — | Y | `RESTRICT`: a selected module is retired, not deleted |
| `included` | tinyint(1) | no | 1 | Y | |
| `position` | int unsigned | no | 0 | Y | |

Unique: `(form_id, module_id)`. Index: `(form_id, position)`.

**`odk_form_builds`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `form_id` | bigint unsigned | no | — | Y | `RESTRICT`. Builds are history |
| `number` | int unsigned | no | — | Y | |
| `central_version` | varchar(64) bin | no | — | Y | Decided before the first remote write |
| `template_revision_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `requested_by` | bigint unsigned | yes | NULL | Y | Host user, `SET NULL` |
| `input_hash` | char(64) | no | — | Y | |
| `mapping_hash` | char(64) | no | — | Y | Addition (M1) |
| `manifest` | json | no | — | Y | Immutable. See shape below |
| `mapping` | json | no | — | Y | Immutable. Array of `{path, data_table_id, data_table_name, variables: [{name, variable_id, type, list_name}]}` |
| `schema` | json | yes | NULL | N | Central's field list, written once when read back |
| `step` | varchar(32) | no | `built` | N | `BuildStep` enum: `built`, `uploaded`, `attachments_done`, `schema_read`, `published`, `access_granted`, `draft_restored` |
| `progress` | json | no | — | N | Addition. `{attachments: [{name, uploaded_at}], linked_lists: [name], …}` |
| `deployed_at` | datetime | yes | NULL | N | Addition |
| `published_at` | datetime | yes | NULL | N | Addition |

Unique: `(form_id, number)`, `(form_id, central_version)`. Index: `(form_id, input_hash)`, `(template_revision_id)`. Media collections `workbook` (single) and `attachments`.

Manifest top-level keys, all order-bearing values as arrays: `languages` (ordered tags), `default_language`, `settings`, `modules` (`[{module_id, key, variant_id, owner_id, content_hash}]`), `rows` (resolved rows in form order), `choice_lists` (`[{list_name, choices: [{name, filter_key, texts, extra, origin, hidden}]}]`), `attachments` (`[{name, delivery, source, digest}]`). C6 owns the exact inner shape. List queries must not select `manifest`, `mapping`, `schema` or `progress`; the model provides `scopeWithoutPayload()`.

#### Access and operations

**`odk_projects`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id`, `owner_key` | | | | Y, G | NULL = the platform's own project (A5) |
| `central_project_id` | int unsigned | yes | NULL | Y | NULL while creation on Central is unfinished |
| `name` | varchar(255) | no | — | Y | |
| `archived_at` | datetime | yes | NULL | N | |

Unique: `(owner_key)`, `(central_project_id)`. The first makes concurrent first callers converge on one row (C5).

**`odk_app_users`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `project_id` | bigint unsigned | no | — | Y | `RESTRICT` (required: base column of `shared_key`) |
| `display_name` | varchar(255) | no | — | Y | |
| `scope` | varchar(16) | no | — | Y | `owner` or `enumerator` |
| `central_id` | int unsigned | yes | NULL | Y | Addition. Central's actor id, needed to assign and revoke |
| `token` | text | yes | NULL | N | `encrypted` cast, in `$hidden` |
| `revoked_at` | datetime | yes | NULL | N | |
| `shared_key` | bigint unsigned | yes | generated | G | Addition. `storedAs("if(`scope` = 'owner' and `revoked_at` is null, `project_id`, null)")` |

Unique: `(shared_key)`: at most one live shared credential per project. Index: `(project_id)`.

**`odk_app_user_forms`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `app_user_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `form_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `central_assigned_at` | datetime | yes | NULL | N | Addition. Lets publish resume unfinished access |

Unique: `(app_user_id, form_id)`. Index: `(form_id)`.

**`odk_operations`**

No column is fillable. Every write goes through the `Operations` service with the query builder.

| Column | Type | Null | Default | Notes |
| --- | --- | --- | --- | --- |
| `subject_type` | varchar(32) | no | — | `odk_template`, `odk_form`, `odk_entity_list` or the literal `odk_owner` |
| `subject_id` | bigint unsigned | no | — | No foreign key |
| `owner_id` | bigint unsigned | yes | NULL | Addition. Host owner, `RESTRICT`. Denormalised from the subject at start |
| `parent_id` | bigint unsigned | yes | NULL | Addition. `odk_operations`, `SET NULL`. A pull started by an archive |
| `type` | varchar(32) | no | — | `template_import`, `deploy`, `publish`, `translation_import`, `pull`, `entity_list_sync`, `archive` |
| `lock_kind` | varchar(32) | no | — | Permanent record of which lock the run took |
| `active_lock` | varchar(32) | yes | — | Equals `lock_kind` while the run is unfinished, NULL afterwards |
| `status` | varchar(16) | no | — | `queued`, `running`, `succeeded`, `failed` |
| `step` | varchar(64) | yes | NULL | |
| `attempts` | smallint unsigned | no | 0 | Addition. Incremented by each claim; the fencing token |
| `lock_version` | int unsigned | no | 0 | Addition. Incremented by every guarded update ([section 5.4](#54-ownership-guard)) |
| `counts` | json | no | — | Object of integer counters |
| `errors` | json | no | — | Array of redacted error entries ([section 5.6](#56-failure-notifications-and-redaction)) |
| `context` | json | no | — | Addition. Per-run state: build id, consumed stale hint, pull cursor, archive progress |
| `failure_code` | varchar(64) | yes | NULL | Addition |
| `cause_key` | varchar(191) | yes | NULL | Addition |
| `requested_by` | bigint unsigned | yes | NULL | Host user, `SET NULL`. NULL for system work |
| `queued_at` | datetime | no | — | |
| `started_at` | datetime | yes | NULL | First claim |
| `heartbeat_at` | datetime | yes | NULL | |
| `expires_at` | datetime | no | — | Addition. The takeover deadline |
| `finished_at` | datetime | yes | NULL | |
| `notified_at` | datetime | yes | NULL | Addition |

Unique: `odk_operations_active_lock_unique (subject_type, subject_id, active_lock)`. MySQL treats NULLs in a unique key as distinct, so finished rows accumulate as history and at most one row per subject and lock kind is unfinished.

Check constraint, added with a raw statement (the schema builder has no API): `ALTER TABLE odk_operations ADD CONSTRAINT odk_operations_lock_matches_state CHECK ((active_lock IS NULL) = (finished_at IS NOT NULL))`. MySQL 8.0.16+ enforces it. It makes "terminal but still locked" and "unlocked but unfinished" impossible.

Index: `(subject_type, subject_id, id)`, `(owner_id, id)`, `(status, expires_at)`, `(cause_key, notified_at)`, `(parent_id)`. Media collection `input` (single file).

#### Submissions and collected data

**`odk_submissions`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `form_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `form_build_id` | bigint unsigned | yes | NULL | Y | `RESTRICT`. NULL until matched |
| `central_id` | varchar(255) bin | no | — | Y | Never changes |
| `current_instance_id` | varchar(255) bin | no | — | Y | |
| `central_version` | varchar(64) bin | no | — | Y | Form version string the submission arrived with |
| `review_state` | varchar(16) | yes | NULL | Y | Central's value; NULL = received |
| `submitter_id` | int unsigned | yes | NULL | Y | |
| `submitter_name` | varchar(255) | yes | NULL | Y | |
| `device_id` | varchar(255) | yes | NULL | Y | |
| `submitted_at` | datetime(3) | no | — | Y | |
| `central_updated_at` | datetime(3) | yes | NULL | Y | |
| `edit_count` | int unsigned | no | 0 | Y | Addition |
| `attachments_expected` | int unsigned | no | 0 | Y | |
| `attachments_present` | int unsigned | no | 0 | Y | Addition |
| `revision` | int unsigned | no | 1 | N | Addition. Local counter, bumped whenever stored content or review state changes |
| `records_revision` | int unsigned | yes | NULL | N | |
| `host_revision` | int unsigned | yes | NULL | N | |
| `content` | json | no | — | Y | Answers as Central returned them |

Unique: `(form_id, central_id)`. Index: `(form_id, submitted_at)`, `(form_build_id)`, `(form_id, review_state)`.

Time handling: the model sets `$dateFormat = 'Y-m-d H:i:s.v'` (all its datetime columns are precision 3 or NULL-able timestamps, which accept it). Central sends UTC. Eloquent formats a Carbon in its own zone without converting, so a UTC value saved under a non-UTC `app.timezone` shifts on read. A `CentralTimestamp` cast converts to `config('app.timezone')` on write. C9's non-UTC host test relies on it.

**`odk_submission_attachments`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `submission_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `name` | varchar(255) bin | no | — | Y | |
| `fetched_at` | datetime | yes | NULL | Y | NULL = expected, not yet stored |

Unique: `(submission_id, name)`. Media collection `file` (single file).

**`odk_data_tables`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id`, `owner_key` | | | | Y, G | NULL = shared structure. A private template's tables take its owner |
| `name` | varchar(255) bin | no | — | Y | |
| `label` | varchar(255) | no | — | Y | |
| `key_variable` | varchar(255) bin | yes | NULL | Y | A variable name, not a foreign key (avoids a cycle) |

Unique: `(owner_key, name)`.

**`odk_data_mappings`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `template_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | Owner for a repeat in that team's own questions |
| `path` | varchar(500) bin | no | `''` | Y | `''` = root |
| `data_table_id` | bigint unsigned | no | — | Y | `RESTRICT`. Not unique: many mappings may target one table |
| `is_override` | tinyint(1) | no | 0 | Y | Addition. Set by `SetDataMapping`; import leaves overridden rows alone |

Unique: `(template_id, owner_key, path)`. Index: `(data_table_id)`.

**`odk_variables`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `data_table_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id`, `owner_key` | | | | Y, G | Owner extension of a shared table |
| `name` | varchar(255) bin | no | — | Y | |
| `label` | varchar(500) | yes | NULL | Y | |
| `type` | varchar(64) | no | — | Y | |
| `position` | int unsigned | no | 0 | Y | |
| `choice_list_id` | bigint unsigned | yes | NULL | Y | `SET NULL`. A display hint only; exports read build manifests |
| `retired_at` | datetime | yes | NULL | Y | Addition (A9) |

Unique: `(data_table_id, owner_key, name)`. Index: `(data_table_id, position)`.

**`odk_records`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `submission_id` | bigint unsigned | no | — | Y | `CASCADE` |
| `source_path` | varchar(500) bin | no | `''` | Y | Instance path including indexes, `''` = root |
| `owner_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `data_table_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `parent_id` | bigint unsigned | yes | NULL | Y | `odk_records`, `CASCADE` |
| `submission_revision` | int unsigned | no | — | Y | |
| `values` | json | no | — | Y | Object: variable name to answer. Multi-select stored once as an array |

Unique: `(submission_id, source_path)`. Index: `(data_table_id, owner_id, id)` for chunked export, `(parent_id)`.

#### Reference data

**`odk_entity_lists`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `owner_id`, `owner_key` | | | | Y, G | NULL = shared |
| `name` | varchar(255) bin | no | — | Y | |
| `properties` | json | no | — | Y | Array of `{"name": "…"}` in definition order |
| `delivery` | varchar(16) | no | `csv` | Y | `csv` or `central`. A shared list is always `csv` (A7), enforced by the C8 actions |
| `last_synced_at` | datetime | yes | NULL | N | Addition |

Unique: `(owner_key, name)`.

**`odk_entities`**

| Column | Type | Null | Default | Fill | Notes |
| --- | --- | --- | --- | --- | --- |
| `entity_list_id` | bigint unsigned | no | — | Y | `RESTRICT` |
| `owner_id` | bigint unsigned | yes | NULL | Y | `RESTRICT`. No `owner_key`: it is in no key |
| `uuid` | char(36) | no | — | Y | |
| `label` | varchar(500) | no | — | Y | |
| `properties` | json | no | — | Y | Object: property name to string value |
| `origin` | varchar(16) | no | `platform` | Y | `platform` or `submission` |
| `submission_id` | bigint unsigned | yes | NULL | Y | `SET NULL` |
| `central_version` | int unsigned | yes | NULL | N | |
| `pushed_at` | datetime | yes | NULL | N | |
| `deleted_at` | datetime | yes | NULL | N | Addition. Pending deletion on Central; the row is removed once the deletion is pushed. Not Laravel soft deletes |

Unique: `(entity_list_id, uuid)`. Index: `(entity_list_id, owner_id)`, `(submission_id)`.

### 2.8 Sufficiency check against sections 4–9

| Later need | Covered by |
| --- | --- |
| C3: stable ids on re-import, upsert by key | Natural unique keys on modules, variants, rows, lists, choices, texts, attachments, mappings, variables |
| C3: retain referenced parents outside the current definition | `retired_at` on modules, rows, lists, choices, variables |
| C3: identical upload adds history only | `odk_template_revisions (template_id, checksum)` |
| C3: preserve mapping overrides | `odk_data_mappings.is_override` |
| C4: one resolution per owner | Owner-keyed variants, choices, hidden choices, texts, owner languages |
| C4: changed base and stale text | `base_content_hash`, `source_hash` |
| C5: converge on one project and one shared credential | `odk_projects (owner_key)`, `odk_app_users (shared_key)` |
| C6: persist before remote write, resume each step | `central_version` NOT NULL, `step`, `progress`, operation `context` |
| C6: M1 | `mapping`, `mapping_hash` |
| C6: consume and restore the stale hint | `stale_since`, `stale_reason`, operation `context` |
| C7: source hash seen by the translator | `odk_texts.source_hash`, operation `input` media |
| C8: push deletions, adopt once by UUID | `deleted_at`, `(entity_list_id, uuid)`, `origin`, `central_version` |
| C9: discover by metadata only | `current_instance_id`, `edit_count`, `review_state`, `attachments_expected`, `attachments_present`, `central_updated_at` |
| C9: revision-aware stages | `revision`, `records_revision`, `host_revision`, `submission_revision` |
| C9: removal notification without the deleted row | Operation `context` ([risk 7](#8-open-questions-and-risks)) |
| C9: archive blocks changes, final pull allowed | `odk_operations.owner_id`, `parent_id`, `odk_projects.archived_at`, `odk_forms.closed_at` |
| C10: historical columns and choices | Build `manifest` and `mapping`; `odk_records (data_table_id, owner_id, id)` |

### 2.9 Additions beyond the design's column list

| Column | Why the design needs it |
| --- | --- |
| `retired_at` on `odk_survey_rows`, `odk_choice_lists`, `odk_choices`, `odk_variables` | Section 4 step 5 retains "referenced parents outside the current definition until their dependants are resolved" and A9 keeps variables with historical values. The design gives a retirement marker to modules only. Without one, a template choice that a team has reworded or hidden must be either deleted (losing owner content) or left indistinguishable from current content |
| `odk_operations.context` | Per-run state has no home: the build being deployed, the consumed stale hint to restore on failure, the pull cursor, archive progress, pending removal identities |
| `odk_operations.owner_id` | "Pull failures identify the form and owner", owner-scoped history and authorisation, and "archive blocks new changes" all need the owner without a join through a polymorphic subject |
| `odk_operations.parent_id` | The final pull must run while an archive holds the owner |
| `odk_operations.attempts`, `lock_version`, `expires_at` | Fencing, the affected-rows trap and timeout takeover ([section 5](#5-operations-c2c)) |
| `odk_operations.failure_code`, `cause_key`, `notified_at` | Safe user message by code; one notification per cause |
| `odk_operations.lock_kind`, `queued_at`, `heartbeat_at` | History of which lock a finished run held; queue and liveness times |
| `odk_form_builds.mapping_hash` | M1 compares the resolved mapping as well as the form hash |
| `odk_form_builds.progress`, `deployed_at`, `published_at` | "Upload and record attachments individually"; a single `step` cannot hold per-attachment progress. Snapshot time is `created_at` |
| `odk_submissions.edit_count`, `attachments_present`, `revision` | Section 7 Discover compares edit and attachment counts; `records_revision` and `host_revision` need a current revision to compare with |
| `odk_app_users.central_id`, `shared_key` | Revocation and assignment need Central's actor id; convergence on one shared credential needs a key |
| `odk_app_user_forms.central_assigned_at` | "Resume unfinished access" |
| `odk_data_mappings.is_override` | "Preserving explicit mapping overrides" |
| `odk_entities.deleted_at`, `odk_entity_lists.last_synced_at` | "Push platform changes and deletions" needs a tombstone until pushed |
| `odk_template_revisions.original_filename` | Shown in revision history |

## 3. Models

All in `Stats4sd\OdkLink\Core\Models`, flat. Factories in `Stats4sd\OdkLink\Core\Database\Factories`.

### 3.1 Rules for all models

- `$fillable` is exactly the columns marked `Y` in [section 2.7](#27-tables). No `$guarded = []`. `owner_key` and `shared_key` are never written. Columns marked `N` are assigned explicitly by the one service that owns the transition.
- `$table` is set explicitly. Casts are declared in `casts()`.
- No `booted()` side effects: no dispatching, no remote calls, no writes to other rows, no notifications. The only permitted hooks are pure refusals that write nothing: the deletion guard ([section 5.9](#59-deletion-guards)), write-once `owner_id`, and immutable build attributes.
- No global scopes. No ambient owner. A query names its owner or starts from a model that determines it.
- `owner_id` is write-once: `WriteOnceOwner` throws `OwnerIsImmutable` if an update dirties it. Changing visibility is not a designed operation.
- JSON columns default through `$attributes`.
- `Owned` interface: every model implements `ownerId(): ?int` returning the owner that governs access to the row (its own `owner_id`, else the ancestor's). `AccessGate` uses it to derive the owner from the subject instead of trusting a caller.
- No dependence on the host's `HasFactory`, traits or relations. The host owner model needs no trait.
- No model uses `SoftDeletes`.

### 3.2 Morph aliases

- Every package model has a stable alias: its table name in the singular (`odk_template`, `odk_survey_row`, `odk_form_build`, …). The 27 pairs live in one constant, `Stats4sd\OdkLink\Core\Support\MorphAliases::MAP`.
- Registration, in the provider's `packageBooted()`: `Relation::morphMap(MorphAliases::MAP)`. This merges and does **not** call `enforceMorphMap()` or `requireMorphMap()`, so a host's unmapped polymorphic models keep working. A host that enforces its own map is unaffected in either boot order, because merging adds our 27 entries to it.
- **Host models are never put in the map.** Mapping the owner class would change `Team::getMorphClass()` everywhere, including the host's own role, media and notification tables.
- The owner as an operation subject is stored as the literal `odk_owner`. `OperationSubject::of(Model $subject): array{0: string, 1: int}` returns `['odk_owner', $key]` for an instance of the configured owner class, the alias for a package model, and throws for anything else. `Operation` overrides `newMorphTo()` to return `OperationSubjectMorphTo`, whose `createModelByType()` maps `odk_owner` to the configured owner class. Eager loading `subject` then works for every subject type.
- Package code never calls `associate()`, `getMorphClass()` or a `morphMany` write with a host model. An architecture test asserts it.

Aliases in use in C2: `odk_texts.item_type` (`odk_survey_row`, `odk_choice`), `odk_operations.subject_type` (`odk_template`, `odk_form`, `odk_entity_list`, `odk_owner`), `media.model_type` (`odk_template_revision`, `odk_template_attachment`, `odk_form_build`, `odk_operation`, `odk_submission_attachment`).

Tests (core, C2a): the map equals a literal snapshot so a rename is deliberate; each model's `getMorphClass()` is its alias; the test host `Team::getMorphClass()` is still its class name after boot and a fixture `Note` morphing to `Team` round-trips; with `Relation::requireMorphMap()` switched on, package text, media and operation writes still succeed, including an owner-subject operation; stored `item_type`, `subject_type` and `model_type` values are aliases.

### 3.3 Per model

Fillable is defined by section 2.7 and not repeated. `HasMedia` models register every collection with `->useDisk(OdkLinkStorage::disk())`.

| Model | Table | Casts | Relations | Factory states |
| --- | --- | --- | --- | --- |
| `Template` | `odk_templates` | `settings` array, `withdrawn_at` datetime | `owner`, `defaultLanguage`, `currentRevision`, `revisions`, `modules`, `choiceLists`, `attachments`, `forms`, `dataMappings`, `operations` (morph) | `shared` (default), `ownedBy($owner)`, `withdrawn` |
| `TemplateRevision` | `odk_template_revisions` | `imported_at` datetime | `template`, `creator`, `builds`. Media | `imported`, `failed` |
| `Module` | `odk_modules` | booleans, `retired_at` datetime | `template`, `owner`, `variants`, `templateVariant`, `formModules` | `optional`, `replaceable`, `ownedBy`, `retired` |
| `ModuleVariant` | `odk_module_variants` | `managed_by` enum | `module`, `owner`, `surveyRows` | `replacementFor($owner)`, `hostManaged`, `teamManaged` |
| `SurveyRow` | `odk_survey_rows` | `extra` array, `retired_at` datetime | `variant`, `choiceList`, `texts` (morph) | `select($list)`, `group`, `repeat`, `closing`, `retired` |
| `TemplateAttachment` | `odk_template_attachments` | `source` enum | `template`, `choiceList`. Media | `file`, `fromChoiceList`, `fromEntityList` |
| `ChoiceList` | `odk_choice_lists` | booleans, `extra_fields` array, `retired_at` | `template`, `owner`, `choices` | `ownersMayAdd`, `ownersMayHide`, `ownedBy`, `retired` |
| `Choice` | `odk_choices` | `extra` array, `retired_at` | `choiceList`, `owner`, `texts` (morph), `hiddenBy` | `ownedBy`, `filtered($key)`, `retired` |
| `HiddenChoice` | `odk_hidden_choices` | — | `owner`, `choice` | — |
| `Language` | `odk_languages` | — | `texts`, `ownerLanguages` | `tag($tag)` |
| `OwnerLanguage` | `odk_owner_languages` | — | `owner`, `language` | — |
| `Text` | `odk_texts` | `field` enum | `item` (morphTo), `language`, `owner` | `label`, `hint`, `ownedBy`, `for($item)` |
| `Form` | `odk_forms` | four datetimes | `template`, `owner`, `formModules`, `builds`, `draftBuild`, `publishedBuild`, `submissions`, `operations` (morph) | `stale`, `closed`, `withDraft`, `published` |
| `FormModule` | `odk_form_modules` | `included` boolean | `form`, `module` | `excluded` |
| `FormBuild` | `odk_form_builds` | `manifest`, `mapping`, `schema`, `progress` array, `step` enum, datetimes | `form`, `templateRevision`, `requester`, `submissions`. Media | `built`, `uploaded`, `deployed`, `published` |
| `Project` | `odk_projects` | `archived_at` datetime | `owner`, `appUsers` | `platform`, `ownedBy`, `provisioned`, `archived` |
| `AppUser` | `odk_app_users` | `scope` enum, `token` encrypted, `revoked_at` datetime | `project`, `forms` (belongsToMany through `AppUserForm`) | `shared`, `enumerator`, `revoked` |
| `AppUserForm` | `odk_app_user_forms` | `central_assigned_at` datetime | `appUser`, `form` | `assigned` |
| `Operation` | `odk_operations` | `type`, `lock_kind`, `status` enums, three arrays, datetimes | `subject` (custom morphTo), `owner`, `parent`, `children`, `requester`. Media | `queued`, `running`, `succeeded`, `failed`, `expired`, `for($subject, $type)` |
| `Submission` | `odk_submissions` | `content` array, `CentralTimestamp` on both Central times | `form`, `build`, `attachments`, `records` | `matched($build)`, `unmatched`, `rejected`, `edited` |
| `SubmissionAttachment` | `odk_submission_attachments` | `fetched_at` datetime | `submission`. Media | `fetched`, `missing` |
| `DataTable` | `odk_data_tables` | — | `owner`, `variables`, `mappings`, `records` | `shared`, `ownedBy` |
| `DataMapping` | `odk_data_mappings` | `is_override` boolean | `template`, `owner`, `dataTable` | `root`, `repeat($path)`, `override` |
| `Variable` | `odk_variables` | `retired_at` datetime | `dataTable`, `owner`, `choiceList` | `select($list)`, `ownedBy`, `retired` |
| `Record` | `odk_records` | `values` array | `submission`, `owner`, `dataTable`, `parent`, `children` | `root`, `childOf($record)` |
| `EntityList` | `odk_entity_lists` | `properties` array, `delivery` enum | `owner`, `entities` | `shared`, `ownedBy`, `central` |
| `Entity` | `odk_entities` | `properties` array, `origin` enum, datetimes | `entityList`, `owner`, `submission` | `fromSubmission`, `pushed`, `pendingDeletion`, `ownedBy` |

- `owner`, `creator` and `requester` are `belongsTo` relations to the configured owner and user classes, resolved through `ConfiguredModels`.
- The `Operation` factory writes with `forceFill()`: it is the only way to build an operation outside the service and is for tests alone.
- `FormBuild` uses `ImmutableAttributes`: an update that dirties `form_id`, `number`, `central_version`, `template_revision_id`, `input_hash`, `mapping_hash`, `manifest` or `mapping` throws `BuildIsImmutable`.
- `Submission` sets `$dateFormat = 'Y-m-d H:i:s.v'`.
- `ConfiguredModelRegistry` and the `models.registry` config key are deleted: with fixed table names and aliases nothing looks a model up by table.

## 4. Host API (C2b)

### 4.1 Contracts

```php
namespace Stats4sd\OdkLink\Core\Contracts;

/** @phpstan-require-extends \Illuminate\Database\Eloquent\Model */
interface FormOwner
{
    /** False once the owner must no longer change, deploy or be polled. */
    public function isActiveOwner(): bool;

    /** Whether DistributeTemplate should create a form for this owner. Privacy is checked by the core first. */
    public function receivesTemplate(Template $template): bool;

    /** The name shown in notifications and on admin screens. */
    public function ownerName(): string;
}

interface PlatformUser extends \Illuminate\Contracts\Auth\Authenticatable
{
    public function notify($instance);

    public function routeNotificationFor($driver, $notification = null);
}

interface OdkLinkAuthorizer
{
    public function allows(?PlatformUser $actor, AccessRequest $request): bool;
}

interface SubmissionProcessor
{
    public function process(SubmissionChange $change): void;
}

interface OperationNotifier
{
    /** @param \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model&PlatformUser> $recipients */
    public function send(OperationNotification $notification, \Illuminate\Support\Collection $recipients): void;
}

interface AdministratorResolver
{
    /** @return \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model&PlatformUser> */
    public function administrators(): \Illuminate\Support\Collection;
}
```

- `FormOwner` loses every relation method, `country()`, the lookup-list methods, `createLinkedOdkProject()` and the `should_receive_all_xlsform_templates` docblock property (F31). `ownerName()` replaces `getName()`. It is the one method beyond the two the design names; notifications need it.
- `AdministratorResolver` replaces `RoleResolver` (same job, honest name). `EmptyRoleResolver` becomes `NoAdministrators`.
- `SubmissionChange` is a final readonly value: `formId`, `ownerId`, `centralId`, `?submissionId`, `revision`, `outcome` (`SubmissionOutcome` enum: `New`, `Revised`, `Removed`). C9 calls it; the signature lands now so the contract stops importing a deleted model.
- `CurrentOwnerResolver` is removed with no replacement.
- `ChoiceListCsvProvider` and `BuildingForm` do not exist in today's code although the design says "keep". They are defined by C4 and C6 where they are first called, together with their config keys. C2 adds nothing for them.

### 4.2 Authorisation

```php
namespace Stats4sd\OdkLink\Core\Authorization;

enum Ability: string
{
    case TemplatesManage = 'templates.manage';
    case TemplatesPublish = 'templates.publish';
    case ChoiceListsManage = 'choiceLists.manage';
    case OwnerChoicesManage = 'ownerChoices.manage';
    case FormsDeploy = 'forms.deploy';
    case FormsPublish = 'forms.publish';
    case TextsManage = 'texts.manage';
    case EntityListsManage = 'entityLists.manage';
    case SubmissionsView = 'submissions.view';
}

enum Access: string
{
    case View = 'view';
    case Change = 'change';
}

final readonly class AccessRequest
{
    public function __construct(
        public Ability $ability,
        public Access $access,
        /** The owner whose content is touched. Null means platform scope: shared rows and admin-only settings. */
        public (Model&FormOwner)|null $owner,
        /** The specific row, when there is one. Always set for retries, downloads and deletes. */
        public ?Model $subject = null,
    ) {}

    public function isOwnerContent(): bool;
}

final readonly class Actor
{
    public static function user(Model&PlatformUser $user): self;

    /** For scheduled and internal work only. Never built from request input. */
    public static function system(string $reason): self;

    public function isSystem(): bool;

    public function user(): (Model&PlatformUser)|null;
}

final class AccessGate
{
    public function allows(Actor $actor, Ability $ability, Access $access, ?Model $subject = null, (Model&FormOwner)|null $owner = null): bool;

    /** @throws AccessDenied|OwnerMismatch|OwnerInactive */
    public function authorize(Actor $actor, Ability $ability, Access $access, ?Model $subject = null, (Model&FormOwner)|null $owner = null): void;
}
```

`AccessGate` is the single entry point for actions, jobs, the download route and the UI. Its decision, in order:

1. If a subject is given, derive its owner with `Owned::ownerId()`. If the caller also passed an owner and the two differ, throw `OwnerMismatch` (a forged owner id). The derived owner is the one used.
2. If `access` is `Change` and the owner exists and is inactive, throw `OwnerInactive`. Views of an inactive owner continue.
3. A system actor is allowed. It still passed steps 1 and 2.
4. Otherwise return `OdkLinkAuthorizer::allows($actor->user(), new AccessRequest(...))`.

`AccessDenied` extends `Illuminate\Auth\Access\AuthorizationException`, so an uncaught denial is a 403.

As built: the accessor is `Actor::platformUser()`, because `user()` is the static constructor. A subject with no owner of its own plus a named owner is that owner's request, not a mismatch; this is how a team acts on a shared row. The owner model as subject is its own owner. `allows()` returns false for an inactive owner and still throws on a forged one.

Default implementation: `DenyAllAuthorizer`, which returns `false`. A host that installs the packages and configures nothing can do nothing (D27).

How a host grants: it sets `odk-link.contracts.authorizer` to its own class. The package also ships `GateAuthorizer`, which calls `Gate::forUser($actor)->allows('odk-link.' . $ability->value, [$request])`. An undefined gate denies. It is opt-in, not the default, because a host's blanket `Gate::before()` for a super-admin role would silently grant `Change` on team content, which D28 requires to be an explicit grant.

The read-only admin rule (D27–28):

- The core always states which owner's content is touched and whether the call views or changes it. A platform-scope grant (`owner === null`) is never reused for an owner-scoped request: the authoriser is asked again with that owner.
- The host answers each combination. The documented pattern, implemented by the reference app's `ReferenceAuthorizer` and by a `GateAuthorizer` example in the README: an admin gets `View` for any owner; `Change` on owner content needs either membership of that owner with the ability, or a separate, named edit grant.
- The Filament package reads the same gate to hide actions and to mark owner content read-only. It never decides on its own.
- Test profiles (C1 seeded four): platform admin, platform admin with the edit grant, team member with abilities, user with nothing.

Ability by operation type (used by `Operations::start()`, retries and the `input` download): `template_import` → `templates.manage`; `deploy` → `forms.deploy`; `publish` → `forms.publish`; `translation_import` → `texts.manage`; `pull` → `submissions.view`; `entity_list_sync` → `entityLists.manage`; `archive` → `templates.publish` at platform scope. The last two mappings and the actions the nine abilities do not obviously cover are [open question 2](#8-open-questions-and-risks).

### 4.3 Boot validation

Two layers, because a check that queries the database at boot breaks `migrate`, `config:cache` and `package:discover` on a fresh install.

**Static (no database), `HostConfiguration`.** Built in `packageBooted()`. Collects every problem instead of stopping at the first.

- `HostConfiguration::problems(): list<Precondition>` and `assertValid(): void`, which throws `HostNotConfigured` listing every problem.
- Outside the console the provider calls `assertValid()` at boot, so the first web request names every missing piece.
- In the console nothing is thrown at boot. Every package command, every package migration (through `HostTables`), and `OperationJob::handle()` call `assertValid()` first. `odk-link:install` and `vendor:publish` therefore work before configuration.

| Code | Checked | Message |
| --- | --- | --- |
| `owner_model.missing` | `models.form_owner` set | `odk-link.models.form_owner is not set. Set ODK_FORM_OWNER_MODEL to your owner model.` |
| `owner_model.invalid` | Class exists, concrete Eloquent model, no required constructor arguments | `odk-link.models.form_owner [X] must be a concrete Eloquent model.` |
| `owner_model.contract` | Implements `FormOwner` | `[X] must implement Stats4sd\OdkLink\Core\Contracts\FormOwner (isActiveOwner, receivesTemplate, ownerName).` |
| `owner_model.key` | `getKeyType() === 'int'` and incrementing | `[X] must use an auto-incrementing integer key. ODK Link reserves owner key 0 for shared rows.` |
| `user_model.missing`, `.invalid`, `.contract`, `.key` | Same four for `models.user_model` and `PlatformUser` | Same wording with `ODK_USER_MODEL` and `PlatformUser (use the Notifiable trait)` |
| `contract.{name}` | Each of `authorizer`, `submission_processor`, `administrators`, `operation_notifier` and, from C6a, `choice_list_csv` is an instantiable implementation of its interface | `odk-link.contracts.{name} [X] must be an instantiable implementation of {Interface}.` |
| `storage.disk.missing` | `storage.disk` names a configured disk | `odk-link.storage.disk [X] is not defined in config/filesystems.php.` |
| `storage.disk.public` | The disk is not `public`, has no `visibility => public`, and a local root is not under `public_path()` or `storage_path('app/public')` | `odk-link.storage.disk [X] is publicly readable. Workbooks and submission files need a private disk.` |
| `config.legacy.{key}` | None of `models.registry`, `contracts.role_resolver`, `contracts.current_owner_resolver`, `storage.xlsforms`, `storage.media`, `owners.main_type`, `odk.aggregator`, `odk.project-password`, `odk.base_endpoint`, `submission.process_method`, `submission.foreign_key_process_method` is present | `Remove odk-link.{key} from config/odk-link.php: it is no longer used. See UPGRADING.md.` |

As built, `HostConfiguration` is a static class and `HostTables` asserts it whole, so any static problem stops the first migration that needs a host table. A `null` contract key selects the provider's default and is not a problem; `contracts.operation_notifier` stays `null` so the Filament default applies. `OdkLinkStorage::disk()` repeats the disk checks at run time.

**Environment (database and services), `odk-link:check`.** Exit code 1 if any error. Run by `odk-link:install` and suitable for a deploy pipeline. It prints the static problems first, then:

| Code | Level | Message |
| --- | --- | --- |
| `tables.owner`, `tables.user` | error | `The owner table [teams] does not exist.` |
| `tables.media` | error | `The media table is missing. Run: php artisan vendor:publish --tag=medialibrary-migrations && php artisan migrate` |
| `tables.odk` | error | `ODK Link tables are missing: odk_forms, …. Run: php artisan vendor:publish --tag=odk-link-migrations && php artisan migrate` |
| `languages.none` | error | `No languages are installed. Run: php artisan odk-link:install-languages` |
| `central.url`, `central.credentials` | warning | `ODK_URL is not set. Template checks, deploys and pulls will be refused until it is.` |
| `central.http_timeouts` (C5) | error | `odk-link.odk.http: connect_timeout, timeout, upload_timeout and get_attempts must be whole numbers above zero, and upload_timeout and get_attempts x timeout must each be below 300 seconds, half of odk-link.operations.running_timeout.` |
| `central.platform_project` (C5, in `odk-link:check` and when the project is first needed) | error | `ODK_PLATFORM_PROJECT_ID is 44, and the platform's account finds no such project on ODK Central. Set it to a project that exists, or remove it to have one created.` |
| `central.sign_in` (C5, in `odk-link:check` only) | warning | `ODK Central could not be used with the platform's account (central_authentication_failed). Template checks, deploys and pulls will fail until it can.` |
| `queue.sync` | warning | `The queue connection is sync. Operations will run inside the request.` |
| `storage.media_default_public` | warning | `The media library's default disk is public. ODK Link stores its own files on [X] regardless.` |

Runtime: an action whose precondition is missing throws `MissingPrecondition` carrying the same code and message (for example an import with no languages installed). Missing Central configuration is never a boot failure: scheduled work logs once and exits (section 6 of the design).

### 4.4 Config after C2

```php
return [
    'models' => [
        'form_owner' => env('ODK_FORM_OWNER_MODEL'),
        'user_model' => env('ODK_USER_MODEL'),
    ],
    'contracts' => [
        'authorizer' => DenyAllAuthorizer::class,
        'submission_processor' => NullSubmissionProcessor::class,
        'administrators' => NoAdministrators::class,
        'operation_notifier' => NullOperationNotifier::class,
    ],
    'odk' => [
        'url' => env('ODK_URL'),
        'username' => env('ODK_USERNAME'),
        'password' => env('ODK_PASSWORD'),
        'platform_project_id' => env('ODK_PLATFORM_PROJECT_ID'), // optional: an existing Central project for C5 to adopt as the shared row
    ],
    'storage' => [
        'disk' => env('ODK_LINK_DISK', 'local'),
    ],
    'routes' => [
        'enabled' => true,
        'prefix' => 'odk-link',
        'middleware' => ['web', 'auth'],
    ],
    'operations' => [
        'connection' => env('ODK_LINK_QUEUE_CONNECTION'),
        'queue' => env('ODK_LINK_QUEUE'),
        'queued_timeout' => 900,   // seconds an operation may wait for a worker
        'running_timeout' => 600,  // seconds between checkpoints before takeover
        'close_expired_schedule' => true,
    ],
    'notifications' => [
        'repeat_after' => 1440, // minutes before the same cause notifies again
    ],
    'languages' => [
        'additional' => [], // 'fr-SN' => 'French (Senegal)'
    ],
];
```

- Added: `contracts.authorizer`, `contracts.administrators`, `storage.disk`, `routes.*`, `operations.*`, `notifications.*`, `languages.*`.
- Removed: `models.registry`, `contracts.role_resolver`, `contracts.current_owner_resolver`, `odk.aggregator`, `odk.base_endpoint`, `odk.project-password`, `storage.xlsforms`, `storage.media` (both read the non-existent `filesystem.default`, P24), `owners.main_type`.
- `OdkLinkAdmin` gains `->authorizer()` only as a convenience that sets the same container binding; the core never depends on the plugin.

### 4.5 Language installer

- Command: `odk-link:install-languages {--refresh-names}`.
- Source: `packages/odk-link-core/resources/data/languages.php`, a committed array of tag to English name covering ISO 639-1. Merged with `odk-link.languages.additional`, which is where a host adds regional tags. No dependency on `ext-intl`.
- Tags are canonicalised (language lower case, region upper case) before insert.
- Idempotent: `insertOrIgnore` on `tag`. A second run inserts nothing and changes nothing. `--refresh-names` additionally updates `name` from the source. It never deletes.
- `odk-link:install` runs it after migrating. The reference `OdkLinkSeeder` calls it. Nothing else seeds a table (F23).

### 4.6 Private storage and downloads

- One disk for every package file: `OdkLinkStorage::disk()` returns `config('odk-link.storage.disk')`. Every media collection on a package model declares `->useDisk()` with it, so the media library's default disk (`public` unless the host changed it) is never used (P30). No conversions, no responsive images.
- Central downloads are written straight to that disk. No hop through `local`.
- No public or temporary URL is ever generated. `getUrl()` on package media is not called anywhere; an architecture test asserts it.

Route, registered from `routes/odk-link.php` when `routes.enabled`:

| Method | URI | Name | Middleware | Controller |
| --- | --- | --- | --- | --- |
| GET | `{prefix}/files/{uuid}` | `odk-link.files.download` | `routes.middleware` | `Http\Controllers\DownloadFileController` (invokable) |

Controller steps:

1. Find the media row by `uuid`. Missing: 404.
2. Its `model_type` must be one of the five package aliases and the owning row must exist, else 404.
3. `AccessGate::authorize(Actor::user($request->user()), $ability, Access::View, $subject)` using the table below. Denied: 403.
4. Stream from the media's disk with `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.

| Owning model | Collection | Ability | Subject passed to the gate |
| --- | --- | --- | --- |
| `TemplateRevision` | `workbook` | `templates.manage` | the template |
| `TemplateAttachment` | `file` | `templates.manage` | the template |
| `FormBuild` | `workbook`, `attachments` | `forms.deploy` | the form |
| `SubmissionAttachment` | `file` | `submissions.view` | the form |
| `Operation` | `input` | the operation type's ability | the operation's subject |

The same check is exposed headlessly as `Actions\DownloadFile::handle(Actor $by, Media $media): StreamedResponse` for a host that disables the route. C6's `DownloadBuildFile` is a thin wrapper over it.

### 4.7 Commands and routes

`getCommands()` returns a literal array. The directory scan is removed.

| Command | PR | Notes |
| --- | --- | --- |
| `odk-link:install` | exists | Publishes config and migrations, offers to migrate, installs languages, runs the check |
| `odk-link:install-languages` | C2b | |
| `odk-link:check` | C2b | |
| `odk-link:close-expired-operations` | C2c | Scheduled every minute by the provider when `operations.close_expired_schedule` is true |

| Removed | When | Replacement |
| --- | --- | --- |
| `odk:trs` (`TestRemoveSub`) | C2a | None |
| `odk:test-csv-media-generation` | C2a | None |
| `odk:get-submissions-quietly` | C2a | None |
| `odk:poll-for-odk-data` | C2a | C9 pull command |
| `app:update-xlsform-drafts` | C2a | C6 `DeployOwnerDrafts` |
| `app:generate-submissions` | C2a | Development only. Returns in `apps/reference/app/Console/Commands` at C9, when published forms exist to submit to. Tracked as a named deferral, not a skip |

- `routes/web.php`, `SubmissionController` and the `submission.update` route are deleted in C2a (P2).
- `OdkUserService`, `HasOdkCentralAccount` and every listener that registered platform users on Central are deleted in C2a (P36, A11).

## 5. Operations (C2c)

Namespace `Stats4sd\OdkLink\Core\Operations`.

### 5.1 State machine

```
            start()                claim()               complete()
 (none) ───────────► queued ───────────────► running ───────────────► succeeded
                       │                        │
                       │ fail() / expiry        │ fail() / expiry
                       └────────────► failed ◄──┘
```

- There is no way back to `queued` and no reuse of a finished row. A retry is a new operation; the domain state it finds (a pending build, a pull cursor) is what makes it resume.
- `queued` is in addition to the HTML's three statuses: the lock must hold while queued.

| Transition | Columns written |
| --- | --- |
| start | `subject_type`, `subject_id`, `owner_id`, `parent_id`, `type`, `lock_kind`, `active_lock = lock_kind`, `status = queued`, `requested_by`, `context`, `counts = {}`, `errors = []`, `queued_at = now`, `expires_at = now + queued_timeout` |
| claim | `status = running`, `attempts + 1`, `lock_version + 1`, `started_at = COALESCE(started_at, now)`, `heartbeat_at = now`, `expires_at = now + running_timeout` |
| checkpoint | `step`, `counts`, `context`, `heartbeat_at = now`, `expires_at = now + running_timeout`, `lock_version + 1` |
| complete | `status = succeeded`, `active_lock = NULL`, `finished_at = now`, `counts`, `lock_version + 1` |
| fail | `status = failed`, `active_lock = NULL`, `finished_at = now`, `failure_code`, `cause_key`, `errors`, `lock_version + 1` |
| notify | `notified_at = now` |

### 5.2 Locks

`active_lock` holds the lock kind. The lock is the tuple `(subject_type, subject_id, active_lock)`.

| Operation type | Subject | `lock_kind` |
| --- | --- | --- |
| `template_import` | `Template` | `template_import` |
| `deploy`, `publish` | `Form` | `form_build` |
| `translation_import` | `Form` | `form_translation_import` |
| `pull` | `Form` | `form_pull` |
| `entity_list_sync` | `EntityList` | `entity_list_sync` |
| `archive` | owner (`odk_owner`) | `owner_archive` |

- A deploy and a publish of one form exclude each other. A pull never blocks either (A6).
- Owner archive additionally blocks every other start for that owner: `start()` refuses with `OwnerArchiving` when an unfinished `owner_archive` row exists with the same `owner_id`, unless the new operation's `parent_id` is that row. This is how the final pull runs.
- Project and app-user provisioning (C5) take no operation lock. They converge on the unique keys `odk_projects (owner_key)` and `odk_app_users (shared_key)`.
- Laravel's `ShouldBeUnique` is not used. Its cache lock can outlive a dead worker and is invisible to the UI.

### 5.3 Atomic start, takeover and dispatch

`Operations::start()`:

1. `AccessGate::authorize()` for the type's ability with `Access::Change` on the subject. This also refuses an inactive owner.
2. In `DB::transaction()`:
   - Check for an owner archive (5.2).
   - `INSERT INTO odk_operations (…, active_lock, status, expires_at, …) VALUES (…, :kind, 'queued', :expires, …)`.
   - On `UniqueConstraintViolationException` (MySQL 1062 on `odk_operations_active_lock_unique`), read the holder. If `holder.expires_at > now`, throw `OperationAlreadyRunning` carrying the holder's id. Otherwise take over: `UPDATE odk_operations SET status = 'failed', active_lock = NULL, finished_at = :now, failure_code = 'timed_out', lock_version = lock_version + 1 WHERE id = :holder AND active_lock IS NOT NULL AND expires_at <= :now`, queue `OperationFailed` for the holder, and insert again. At most three attempts, then `OperationAlreadyRunning`.
   - Run the optional `$within` closure with the new operation, so rows that must exist with it (a template revision, for example) commit atomically with the lock.
3. `DB::afterCommit()`: dispatch the job. If `start()` was called inside a caller's transaction, this fires at the outermost commit; if that transaction rolls back, the row and the dispatch both vanish.
4. If dispatch throws: `fail()` the operation with `dispatch_failed` (guarded by `status = 'queued'`), then throw `OperationDispatchFailed`. The lock is released, the caller shows a safe message, and a second start succeeds.
5. If the process dies between commit and dispatch, the row stays `queued` until `expires_at`. Either the next `start()` takes it over or `odk-link:close-expired-operations` closes it. Both produce a terminal `failed` row and one `OperationFailed`.

Notes for MySQL:

- A duplicate-key error does not abort the surrounding transaction in MySQL, so the catch-and-retry is valid inside a caller's transaction and inside a test's wrapping transaction.
- Two starters that both see an expired holder: one `UPDATE` affects one row, the other none; both insert; the unique key admits one; the loser re-reads a fresh holder and throws `OperationAlreadyRunning`.
- A start that waits on another connection's uncommitted insert and hits `innodb_lock_wait_timeout` (error 1205) is reported as `OperationAlreadyRunning`, not as a server error.
- Time comes from the application clock (`now()`), bound as a parameter, so tests can travel. Timeouts are minutes; clock skew between workers is not a concern.

Files and transactions: an uploaded file is stored on the private disk before `start()`. If `start()` throws, the caller removes it. No HTTP call is ever made inside a database transaction.

### 5.4 Ownership guard

A worker holds an `OperationHandle { int $operationId, ?int $attempt }`.

- **Exclusive** (one job owns the run: import, deploy, publish, translation import, entity sync, archive). `claim()` runs `UPDATE … SET status = 'running', attempts = attempts + 1, … WHERE id = :id AND active_lock IS NOT NULL AND (status = 'queued' OR expires_at <= :now)` and returns a handle with the new `attempts`, or `null` when no row matched. A job that gets `null` exits without writing and logs at info: it is a duplicate delivery or a stale job.
- **Shared** (many small jobs under one run: pull). `share()` returns a handle with `attempt = null`. Guards then check only that the operation is still active. Per-item staleness is C9's revision checks.

Every guarded statement has the same predicate: `WHERE id = :id AND active_lock IS NOT NULL` plus `AND attempts = :attempt` for an exclusive handle.

| Call | When | Effect |
| --- | --- | --- |
| `checkpoint($handle, $step, $counts, $context)` | Before each remote change and after each step | One compare-and-set `UPDATE` that records progress and extends `expires_at`. Zero rows affected: throw `OperationSuperseded` |
| `write($handle, $callback)` | Around every result write | `DB::transaction()`: `SELECT id FROM odk_operations WHERE <predicate> FOR UPDATE`; no row: throw `OperationSuperseded`; else run the callback. A takeover's closing `UPDATE` waits for this transaction or has already won |
| `complete($handle, $event, $counts)` | Last step | Guarded `UPDATE` inside the same transaction as the final domain write. Zero rows: throw, and the domain write rolls back with it |

- **The affected-rows trap.** Laravel's MySQL connection reports changed rows, not matched rows. A checkpoint that writes the same values in the same second would report zero and look superseded. Every guarded `UPDATE` therefore increments `lock_version`, so a matched row always changes.
- A superseded worker cannot finish its successor: the successor is a different row id. It cannot overwrite newer state: every write is inside `write()`. It cannot unlock anything: its `complete()` and `fail()` match no row.
- `running_timeout` must exceed the longest single step. Rule for C5: the HTTP timeout is below half of it, and a step that loops checkpoints at least every `running_timeout / 2`.
- `OperationSuperseded` is caught by `OperationJob`, which stops and logs. It is never turned into a failure of the successor.

`OperationJob` (abstract, `ShouldQueue`):

- Constructor: `operationId`, `subjectType`, `subjectId`, `ownerId`. Jobs carry identity, not models.
- `$tries = 1`, `$failOnTimeout = true`, `$timeout` below `running_timeout`. Queue connection and name from config.
- `handle()`: `HostConfiguration::assertValid()`, `claim()` (or `share()`), re-check that the subject exists and the owner is active (else `fail()` with `subject_missing` or `owner_inactive`), then `run(OperationHandle $handle)`. Any other `Throwable` becomes `fail()` with a classified `OperationFailure`.
- `failed(Throwable $e)`: `Operations::abandon($operationId, $e)`, which fails the row only if it is still active. This covers a worker killed by timeout. With `$tries = 1` there is never a legitimate second attempt of the same row, and a successor has a different id.

As built: the holder is read with `lockForUpdate()`, because a REPEATABLE READ snapshot can miss a holder committed later. A timed-out run also gets a `cause_key` and an error entry. `share()` moves the run to running and heartbeats. `checkpoint()` and `complete()` merge counts and context. `increment()` does not extend the deadline. An archive run is authorised at platform scope with no subject.

### 5.5 Outcome events

- Every event implements `ShouldDispatchAfterCommit` and carries ids and scalars only.
- C2c ships `OperationFailed { operationId, type, subjectType, subjectId, ownerId, failureCode, requestedBy }`.
- `complete()` takes the specific success event from the caller (`TemplateImportCompleted`, `FormDraftDeployed`, …; defined by their milestones) and dispatches it after the completing transaction commits.
- A failing operation emits `OperationFailed` always, and the milestone's specific failure event (for example `TemplateImportFailed`) where one exists. Notifications hang off `OperationFailed` alone, so the pair never notifies twice.

### 5.6 Failure, notifications and redaction

```php
final readonly class OperationFailure
{
    public function __construct(
        public string $code,              // 'timed_out', 'dispatch_failed', 'unexpected', 'owner_inactive', 'subject_missing', later 'central_unreachable', …
        public array $params = [],        // for the translated message
        public ?Throwable $exception = null,
        public ?array $central = null,    // ['status' => 404, 'code' => '404.1', 'message' => '…']
        public bool $global = false,      // cause is not specific to the subject (Central down, bad credentials)
    ) {}

    public function causeKey(Operation $operation): string;
}
```

- `cause_key` is `global:{code}` for a global cause, else `{subject_type}:{subject_id}:{type}:{code}`. A milestone may append a discriminator (C9: the unknown form version).
- The user sees `__('odk-link::operations.failures.' . $code, $params)`: a short, translated sentence. Never an exception message (U31).
- `errors` holds entries of `{code, params, central, exception_class, detail}`. `detail` is the redacted exception message and is shown only on the operation screen to a user who passes the gate for that operation.

`Redactor::redact(string $text): string`, applied to `detail`, to the Central message and to every log context the package writes:

- Replaces the configured Central password and username, any `Bearer …` value, app-user tokens in `/key/{token}/` URLs, and every `AppUser` token in scope.
- Replaces `base_path()` with `[app]`, and database host, name and user with `[database]`.
- Drops SQL bindings: a `QueryException` is reduced to its SQLSTATE and driver code.
- Truncates to 2,000 characters.

Notification rules, implemented in one listener on `OperationFailed` (`SendOperationFailureNotification`):

1. Recipients: the requesting user if there is one, else the administrators. `template_import` failures go to the administrators and the requester, de-duplicated.
2. Once per operation: `UPDATE odk_operations SET notified_at = :now WHERE id = :id AND notified_at IS NULL`. Zero rows: stop.
3. Once per cause: that update carries `AND NOT EXISTS` over a derived table of operations with the same `cause_key`, `notified_at >= :now - repeat_after`, and an id above the last `succeeded` operation of the same subject and type (for a global cause: above nothing, so only the time window applies). A subject-specific failure therefore notifies once, stays quiet on every repeat poll, and notifies again after a success or after `repeat_after` (P35).
4. Body: the safe message, the subject's label, `ownerName()`, the operation id. `OperationNotification` gains `operationId`, `subjectLabel` and `ownerName`; the host's `OperationNotifier` turns the id into a link.
5. A notifier that throws is logged (redacted) and never changes the operation's outcome.

The cause check is exact for sequential failures, which is the measured problem. Two failures of one cause finishing in the same instant can both notify; that is accepted.

### 5.7 Expiry sweeper

`odk-link:close-expired-operations` calls `Operations::closeExpired()`: for each row with `active_lock IS NOT NULL AND expires_at <= now`, the same guarded closing `UPDATE` as a takeover, then `OperationFailed`. Scheduled every minute with `withoutOverlapping()`. It gives a lost dispatch or a dead worker a terminal outcome and a notification even if nobody retries.

### 5.8 PHP API for C3–C10

```php
namespace Stats4sd\OdkLink\Core\Operations;

enum OperationType: string
{
    case TemplateImport = 'template_import';
    case Deploy = 'deploy';
    case Publish = 'publish';
    case TranslationImport = 'translation_import';
    case Pull = 'pull';
    case EntityListSync = 'entity_list_sync';
    case Archive = 'archive';

    public function lockKind(): LockKind;

    public function ability(): Ability;
}

enum LockKind: string
{
    case TemplateImport = 'template_import';
    case FormBuild = 'form_build';
    case FormTranslationImport = 'form_translation_import';
    case FormPull = 'form_pull';
    case EntityListSync = 'entity_list_sync';
    case OwnerArchive = 'owner_archive';
}

enum OperationStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}

final readonly class OperationHandle
{
    public function __construct(public int $operationId, public ?int $attempt) {}
}

final class Operations
{
    /**
     * @param  array<string, mixed>  $context
     * @param  (Closure(Operation): ShouldQueue)|null  $job     Built after insert so it can carry the operation id.
     * @param  (Closure(Operation): void)|null  $within         Runs inside the starting transaction.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving|OperationAlreadyRunning|OperationDispatchFailed
     */
    public function start(OperationType $type, Model $subject, Actor $by, array $context = [], ?Closure $job = null, ?Closure $within = null, ?Operation $parent = null): Operation;

    public function claim(int $operationId): ?OperationHandle;

    public function share(int $operationId): OperationHandle;

    /** @throws OperationSuperseded */
    public function checkpoint(OperationHandle $handle, ?string $step = null, array $counts = [], array $context = []): void;

    /** @throws OperationSuperseded */
    public function increment(OperationHandle $handle, string $counter, int $by = 1): void;

    /**
     * @template T
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws OperationSuperseded
     */
    public function write(OperationHandle $handle, Closure $callback): mixed;

    /** @throws OperationSuperseded */
    public function complete(OperationHandle $handle, ?object $event = null, array $counts = []): void;

    /** Returns false when the handle no longer owns the run. */
    public function fail(OperationHandle $handle, OperationFailure $failure): bool;

    public function abandon(int $operationId, Throwable $exception): bool;

    public function closeExpired(): int;

    public function active(Model $subject, LockKind $kind): ?Operation;

    /** Newest first, for FormState and the operation screens. */
    public function latest(Model $subject, ?OperationType $type = null): ?Operation;
}

abstract class OperationJob implements ShouldQueue
{
    public function __construct(public int $operationId, public string $subjectType, public int $subjectId, public ?int $ownerId) {}

    abstract protected function run(OperationHandle $handle): void;

    protected function shared(): bool; // default false
}
```

`increment()` is one atomic `UPDATE … SET counts = JSON_SET(counts, '$.x', COALESCE(JSON_EXTRACT(counts, '$.x'), 0) + :by)`, so pull jobs can count without reading.

### 5.9 Deletion guards

Three layers, each sufficient against a different caller:

1. **Delete actions** (`DeleteTemplate`, `DeleteForm`, and later ones) authorise, compute the impact, refuse or delete children in dependency order. In C2c they are local only. C6 inserts the Central step after the local checks and before the local delete (P17).
2. **Model guard.** Guarded models implement `ReportsDeletionImpact { deletionImpact(): DeletionImpact }` and use `GuardsDeletion`, whose `deleting` hook throws `DeletionRefused` when `! $impact->canDelete()`. It writes nothing and calls nothing remote, so it is a refusal, not orchestration. It makes a stock Filament delete action and a relation-manager delete safe (U5, U7).
3. **Foreign keys** ([section 2.4](#24-foreign-key-policy)) stop query-builder and bulk deletes that skip model events.

| Model | Refused while | Blocker code |
| --- | --- | --- |
| `Template` | any form exists; any owner-owned module, variant, list, choice, hidden choice, text or mapping exists under it; an operation is active | `forms_exist`, `owner_content_exists`, `operation_active` |
| `Form` | any submission exists; an operation is active | `submissions_exist`, `operation_active` |
| `TemplateRevision` | it is the current revision; a build references it | `is_current`, `builds_exist` |
| `Module` | a form selects it; another owner's variant exists | `forms_use_module`, `owner_content_exists` |
| `ModuleVariant` | it is a template variant (removed only with its module by an import) | `template_content` |
| `ChoiceList` | a survey row or attachment references it; an owner choice exists in it | `in_use`, `owner_content_exists` |
| `Choice` | it is a template choice with a hide or owner text | `owner_content_exists` |
| `Language` | any text, owner language or template default uses it | `in_use` |
| `DataTable` | a record or mapping references it | `records_exist`, `in_use` |
| `Variable` | its table has records (retire instead) | `records_exist` |
| `EntityList` | an attachment names it; it holds entities from submissions | `in_use`, `adopted_entities_exist` |
| `FormBuild` | always, while its form exists | `immutable_history` |
| `Project` | an app user or form exists for its owner | `in_use` |
| Host owner | any ODK Link row references it (foreign keys). The package ships an optional `GuardsOwnerDeletion` trait for the host's model that applies layer 2 with `DeletionImpact::forOwner()` | `submissions_exist`, `owner_content_exists` |

Because of D3, an owner's content under a template belongs to that owner's one form. `DeleteForm` (no submissions) therefore removes the owner's modules, variants, lists, choices, hidden choices, texts and mappings for that template, the form's builds and operations, and their media. `DeleteTemplate` then finds no owner content. C4 enforces the converse: owner content under a template requires the owner's form to exist.

```php
final readonly class DeletionImpact
{
    /**
     * @param  list<DeletionBlocker>  $blockers  Reasons deletion is refused. Empty means deletable.
     * @param  list<DeletionEffect>  $removes    Local rows that will go with it.
     * @param  list<RemoteEffect>  $remote       Central objects that will be deleted or left behind. Empty until C6.
     */
    public function __construct(public string $subjectType, public int $subjectId, public string $label, public array $blockers, public array $removes, public array $remote) {}

    public function canDelete(): bool;

    /** @return array{subject: array{type: string, id: int, label: string}, can_delete: bool, blockers: list<array{code: string, count: int, owners: list<int>}>, removes: list<array{kind: string, count: int}>, remote: list<array{kind: string, identifier: string, action: string}>} */
    public function toArray(): array;

    public static function forOwner(Model&FormOwner $owner): self;
}
```

`DeletionBlocker { string $code, int $count, list<int> $ownerIds }`, `DeletionEffect { string $kind, int $count }`, `RemoteEffect { string $kind, string $identifier, string $action }`. Computing an impact runs counts only and never writes.

## 6. Test plan

Suites: **core** (`packages/odk-link-core`), **Filament** (`packages/odk-link-filament`), **reference** (`apps/reference`). All on MySQL with foreign keys on.

### 6.1 Proof items

| Proof item | Test | Suite | PR |
| --- | --- | --- | --- |
| Migrate, roll back, migrate | `Schema/MigrationRoundTripTest`: `migrate:fresh`, a rollback restricted to the package migration path (Spatie's media migration has no `down()`, and a full reset would drop the host tables the test must show untouched), assert no `odk_` table and the host tables untouched, `migrate`. Uses `ChangesSchema` | core | C2a |
| Same, published copies | `Database/PublishedMigrationsTest`: the same round trip on the app's published files; published files equal the package files byte for byte after stripping the timestamp prefix | reference | C2a |
| Schema is what it says (F39) | `Schema/SchemaContractTest`: a PHP array mirroring section 2 lists every foreign key with its delete rule, every unique key, every generated column; asserted with `Schema::getForeignKeys()`, `getIndexes()` and `SHOW CREATE TABLE` | core | C2a |
| Migration with host not configured (F39) | `Schema/HostTablesTest`: each of the four conditions gives its named message; `down()` runs with the config emptied | core | C2a |
| Boot without global unguarding | `Models/GuardingTest`: `Model::isUnguarded()` is false in `setUp`; dataset over 27 models: `fillable ∪ declared non-fillable = column listing − id − timestamps`, no `$guarded = []`; each model `create()`s from `Factory::raw()` restricted to fillable | core | C2a |
| Boot without manual seeding | `Smoke/FreshInstallTest`: migrate, `odk-link:install-languages`, `odk-link:check` exits 0 with nothing else seeded | core, reference | C2b |
| One form per owner per template (D3) | `Models/FormUniquenessTest`: second insert for the same template and owner throws `UniqueConstraintViolationException`; a different owner or template succeeds | core | C2a |
| Same-named lists independent (D6) | `Models/ChoiceListIndependenceTest`: list `yes_no` in two templates are two rows with separate choices; changing one leaves the other; the same name twice in one template is refused | core | C2a |
| Generated owner keys | `Models/OwnerKeyTest`: NULL owner gives 0; two shared rows with one natural key collide; shared and owned coexist; `filter_key` `''` twice collides; update of `owner_id` throws `OwnerIsImmutable` | core | C2a |
| Morph aliases | The five tests in [section 3.2](#32-morph-aliases) | core | C2a |
| Private template descendants | `Models/PrivateTemplateTest`: children of a private template have no owner yet `Template::visibleTo($other)` excludes it and `ownerId()` on a row, choice and text returns the template's owner; the gate denies another team for each | core | C2a (scope), C2b (gate) |
| Owner content through parent deletion | `Schema/OwnerContentProtectionTest`: raw `DELETE` of a template, module, list and choice that has owner content fails on a foreign key; raw delete of a host team with any ODK row fails; no statement leaves a row with `owner_id` changed to NULL | core | C2a |
| Missing contract requirements (F31) | `Host/HostConfigurationTest`: dataset, one row per code in [section 4.3](#43-boot-validation), asserts the code and message; several faults at once are all listed; console boot does not throw, an HTTP request does | core | C2b |
| Denied actions | `Authorization/AccessGateTest`: default authoriser denies all nine abilities; system actor allowed; inactive owner refuses `Change` and allows `View`; forged owner throws `OwnerMismatch`. `Authorization/GateAuthorizerTest`: undefined gate denies | core | C2b |
| Read-only admin and edit grant (D27–28) | `Authorization/ReferenceAuthorizerTest`: four profiles by owner content by `View` and `Change` | reference | C2b |
| Private downloads | `Http/DownloadFileTest`: guest redirected or 401; ungranted user 403; other team's user 403 for each of the five owning models; granted user receives the bytes; unknown uuid 404; host media uuid 404. `Storage/PrivateDiskTest`: every collection's disk is the configured one, nothing lands on `public`, no package code calls `getUrl()` | core; cross-team repeat in reference | C2b |
| Route absence (P2) | `Http/RemovedRoutesTest`: `Route::has('submission.update')` is false; `GET /odk/submissions/1/update` is 404 as guest and as a signed-in user | core, reference | C2a |
| Command list (P36, L84) | `Console/CommandListTest`: the registered `odk-link:*` commands equal the literal list; each removed signature is absent from `Artisan::all()` | core | C2a, C2b |
| Account hooks removed (P36) | Architecture test: no class named `OdkUserService` or `HasOdkCentralAccount`; no listener on `Registered` or password events | core | C2a |
| Duplicate operation starts | `Operations/StartTest`: second start on the same subject and lock throws `OperationAlreadyRunning` while the first is queued and while running; deploy then publish collide; deploy and pull do not; after completion a new start succeeds and history has two rows | core | C2c |
| Duplicate starts, two connections | `Operations/ConcurrentStartTest` (see 6.3) | core | C2c |
| Timeout takeover | `Operations/TakeoverTest`: travel past `expires_at`; a new start succeeds; the old row is `failed`, `timed_out`, unlocked; one `OperationFailed` for it. Same for an expired `queued` row. `closeExpired()` does the same with no new start | core | C2c |
| Dispatch failure | `Operations/DispatchTest`: nothing is pushed inside an open transaction, the job is pushed after commit; a rolled-back caller leaves no row and no job; a throwing dispatcher leaves the row `failed`, `dispatch_failed`, unlocked, throws `OperationDispatchFailed`, and a second start succeeds | core | C2c |
| Stale workers | `Operations/StaleWorkerTest`: claim, expire, take over; the old handle's `checkpoint`, `write` and `complete` throw `OperationSuperseded`; a domain write inside the old `write()` is rolled back; the old `fail()` returns false; the successor is untouched. A second `claim()` of a live row returns null. A checkpoint with unchanged values in a frozen second still succeeds | core | C2c |
| Safe notifications (U31, P35) | `Operations/FailureNotificationTest`: one notification for one failure; ten repeat failures of one cause give one; a success in between resets it; the body holds no exception text. `Operations/RedactorTest`: password, bearer token, key URL, base path, SQL bindings | core | C2c |
| Events after commit | `Operations/OutcomeEventsTest`: `Event::fake()`; nothing is dispatched until the completing transaction commits; a rollback dispatches nothing | core | C2c |
| Deletion guards (U5, U7, P17, F36) | `Deletion/DeletionGuardTest`: dataset over the table in [section 5.9](#59-deletion-guards): `delete()` throws `DeletionRefused` with the blocker code and nothing is removed; unblocked, the delete action removes exactly the listed rows and leaves no orphan text, media or operation. `Deletion/DeletionImpactTest`: `toArray()` shape and counts | core | C2c |
| Stock delete action is safe (U5, U7) | `Deletion/FilamentDeleteActionTest`: a fixture resource's stock delete on a template with a form reports the refusal and deletes nothing | Filament | C2c |
| Same protections in later features | `tests/Support/GuardedActionExpectations.php`: `expectGuarded(Closure $call, Ability $ability, Model $subject)` runs a call as an ungranted user, another team's user, with a forged owner and against an inactive owner. Every action added from C3 on calls it | core | C2b |

### 6.2 Ledger rows

| Row | Final proof | Suite | PR |
| --- | --- | --- | --- |
| L53 | `Models/GuardingTest` (every column a model writes exists and is declared), `Schema/SchemaContractTest`, `Database/PublishedMigrationsTest` (the host maintains no hand-written patch), PHPStan with no new baseline entries | core, reference | C2a |
| L54 | `Schema/MigrationRoundTripTest`, `Database/PublishedMigrationsTest` | core, reference | C2a |
| L74 | `Models/GuardingTest`, `Smoke/FreshInstallTest`, `Host/HostConfigurationTest`; the reference app has no `Model::unguard()` (architecture test) | core, reference | C2b |
| L82 | `Models/FormUniquenessTest`, `ChoiceListIndependenceTest`, `OwnerKeyTest`, `PrivateTemplateTest`, morph alias tests, `Authorization/AccessGateTest`, `Http/DownloadFileTest`, `Deletion/DeletionGuardTest` | core, reference | C2c (last part to land) |
| L83 | `Operations/StaleWorkerTest`, `TakeoverTest`, `DispatchTest`, `ConcurrentStartTest` | core | C2c |
| L84 | `Storage/PrivateDiskTest`, `Http/DownloadFileTest`, `Http/RemovedRoutesTest`, `Console/CommandListTest`, the account-hook architecture test | core, reference | C2b |

### 6.3 Deterministic concurrency on MySQL

The suite wraps each test in a transaction (`RefreshDatabase`). That is compatible with almost everything here, because the guarantees come from one unique key and compare-and-set updates, not from timing.

- **Duplicate start.** Two sequential `start()` calls on the test connection. The second hits the unique key. MySQL does not abort a transaction on a duplicate-key error, so the service's catch-and-read works inside the wrapper.
- **After-commit dispatch.** Laravel's testing transaction manager treats the wrapper as the baseline, so `DB::afterCommit()` callbacks run when the application's own transaction commits and are discarded when it rolls back. Tests use `Queue::fake()` and assert before and after.
- **Timeout takeover and expiry.** `$this->travelTo()` past `expires_at`. The service binds `now()` instead of calling `NOW()`, which is what makes this possible.
- **Stale worker.** Keep the first handle, take over, call the old handle. No second process is needed: the guard is a predicate on a row.
- **Dispatch failure.** Swap the bus dispatcher for one that throws.
- **Process death between commit and dispatch.** Create the queued row with the factory, travel, run `closeExpired()`.
- **A real two-connection race, once.** `Operations/ConcurrentStartTest` opts out of the wrapping transaction, because a second connection cannot see uncommitted rows. It keeps the shared schema and deletes its own `odk_operations`, template and team rows in `tearDown` (re-migrating per test is too slow). It opens a second connection `mysql_second`, cloned from the test connection in the test case. Connection A begins a transaction and inserts the lock without committing. Connection B sets `innodb_lock_wait_timeout = 1` and starts: it must report `OperationAlreadyRunning`. A commits. B starts again: `OperationAlreadyRunning` from the unique key. Assert one unfinished row. Then the reverse: A rolls back, B's start succeeds. No threads, no sleeps beyond the one-second lock wait.
- **Check constraint.** A raw update that nulls `active_lock` without `finished_at` fails with error 3819.

## 7. Documentation and housekeeping per PR

- `RESTRUCTURING.md` status and roadmap; this plan's status; a change log under `docs/change-logs` linked from the [Part C plan](2026-12-01-part-c-redesign.md#implementation-change-logs).
- `packages/odk-link-core/UPGRADING.md`: fresh database, removed models, contracts, config keys, commands, route; new preconditions (media migration, authoriser, private disk, language install).
- `packages/odk-link-core/CLAUDE.md`: replace the domain model, pipeline and "model events" sections, which describe the deleted code.
- `apps/reference`: republished config and migrations, updated README setup steps, lock files.
- Ledger: record the passing test against L53, L54, L74, L82, L83, L84 when the owning PR merges.

## 8. Open questions and risks

Each has a chosen default. None blocks C2.

| # | Question | Chosen default | Alternative |
| --- | --- | --- | --- |
| 1 | Owner and user key type. The design reserves `owner_key = 0`, which presumes integers | Unsigned big integer, auto-incrementing, enforced at boot and at migration | Support UUID or ULID owners with `owner_key` as `COALESCE(owner_id, '')` and `CHAR(36)` foreign keys. Doubles the migration matrix; no known host needs it |
| 2 | The nine abilities do not name: a team's form structure (module selection, replacements, own questions, languages), manual pull, owner archive, app users and QR codes, viewing operations | Structure → `forms.deploy` at owner scope. Manual pull → `submissions.view`. Archive → `templates.publish` at platform scope. App users → `forms.publish` at owner scope. Viewing an operation → its type's ability with `View` | Add `forms.manage`, `appUsers.manage` and `owners.archive`. Cleaner, and the enum makes it a small change, but it alters a list the design fixed. Worth a decision before C4, C5 and C9 use the mappings |
| 3 | Column additions in [section 2.9](#29-additions-beyond-the-designs-column-list), chiefly `retired_at` on four more tables and `context`, `owner_id`, `parent_id` on operations | Add them | Delete unreferenced-or-not content at sweep (loses owner content, contradicting section 4 step 5); keep run state in `counts` (untyped, and overwritten by counters) |
| 4 | Owner deletion. Every owner foreign key is `RESTRICT` (MySQL permits nothing else beside `owner_key`), so a host cannot delete an owner that has any ODK Link row, even with no submissions. The design only says "refuse owner deletion while submissions exist" | C2 ships the refusal and `DeletionImpact::forOwner()`. A `PurgeOwner` action that removes an archived, submission-free owner's rows arrives with archive in C9 | Cascade from the owner on owner-only tables. Reintroduces F36 and is impossible on shared-or-owned tables |
| 5 | The deletion guard is a `deleting` model hook. The design says no model-event orchestration | Allowed: it only refuses, writes nothing and calls nothing. Without it a stock Filament delete reaches the database error instead of a reason | Actions only, with foreign keys as the sole backstop. Users then see a 500 from any delete the UI did not route through an action (U32) |
| 6 | The core no longer ships the `media` migration | Host publishes Spatie's; `odk-link:check` names it if missing | Keep shipping a guarded copy (`if (! Schema::hasTable('media'))`). Hides version drift and makes rollback drop a table the package does not own |
| 7 | **Risk for C9.** "Preserve enough identity for a retryable removal notification without depending on the deleted row" has no table. The HTML rules out soft deletes | Pending removals live in the pull operation's `context` and are carried into the next pull until the host callback succeeds | A 28th table (`odk_submission_removals`) as a durable outbox. More robust if a host processor fails for days. Flagged here so C9 decides with evidence |
| 8 | `odk_variables.choice_list_id` holds one list, but two templates may feed one data table, each with its own list for the same variable | It is a display hint set by the first template to create the variable. Exports use build manifests, as the design requires | Drop the column and always read manifests. Simpler, but the admin variable screen loses its list link |
| 9 | Template attachment sourced from an entity list. The HTML shows a source id; a template is shared and an entity list may be one team's | Store `entity_list_name`, resolve per owner at build (owner's list, else shared). A missing list is a build precondition, as the design says | A foreign key to one list. Cannot express "each team's own `farms` list" |
| 10 | Where "owner archived" is recorded. The owner table is the host's | `odk_projects.archived_at`; `ArchiveOwner` creates the local project row if the owner never deployed. Active means `isActiveOwner()` and not archived | Require the host to persist it and report through `isActiveOwner()`. Makes a core workflow depend on a host write |
| 11 | Operation status adds `queued` to the HTML's three | Four statuses | Treat queued as `running` with `started_at` NULL. Hides lost dispatches on screen |
| 12 | `active_lock` as a plain column cleared in the closing update, plus a check constraint | As specified, matching the design's wording | A generated column `IF(finished_at IS NULL, lock_kind, NULL)`. Equivalent safety, fewer writes, but departs from "release by setting it to NULL" |
| 13 | Boot validation does not throw in the console | Commands, migrations and jobs assert instead | Throw everywhere. Breaks `odk-link:install` and `vendor:publish` on an unconfigured host, which is when they are run |
| 14 | Collation. Identifiers use `utf8mb4_bin`; language tags stay case-insensitive | As specified | Rely on the connection default. `Yes` and `yes` then collide and stored answers can map to the wrong choice |
| 15 | C7's unconfirmed translation file exists before any operation does | Not a C2 concern: C7 stores the candidate on the private disk and attaches it as the operation's `input` at confirmation | A fifth status `awaiting_confirmation` that holds the form lock while a user decides. Blocks the form for an unbounded time |
| 16 | Two failures of one cause finishing in the same instant can both notify | Accepted; sequential repeats (the measured flood) are exact | A named MySQL lock around the cause check |
| 17 | `ChoiceListCsvProvider` and the pre-build hook are described as kept, but neither exists in the code | Defined by C4 and C6 at first use, with their config keys | Define empty interfaces now. Signatures written before their caller tend to be wrong |

## 9. Conflicts between the HTML record and the target design

The target design wins in each case.

| Topic | HTML | Target design | Taken here |
| --- | --- | --- | --- |
| Operation status | `running`, `succeeded`, `failed` | The lock holds "including while queued" | Adds `queued` |
| Provisioning lock | "None needed" | "Serialise provisioning per owner or project" | No operation lock; unique keys on `odk_projects` and `odk_app_users` make first callers converge. C5 owns the rest |
| Archive order | Final pull, then close forms | Close collection on Central first, then the final pull | Design order; `parent_id` lets the pull run under the archive |
| `odk_entities` | Lists `owner_key` | Key is entity list and UUID | No `owner_key`; nothing needs it |
| Template attachment source | "source id" | "source reference or uploaded file" | `choice_list_id` or `entity_list_name` |
| Submission discovery | `attachments_expected` only | Compares edit count and attachment counts | Adds `edit_count`, `attachments_present`, `revision` |
| Build progress | Four `step` values | Per-attachment recording, resumable access and draft restoration | Seven steps plus `progress` |
| Open decisions | D3, D6, D26–28 shown open | Confirmed 2026-12-21 | Confirmed values |

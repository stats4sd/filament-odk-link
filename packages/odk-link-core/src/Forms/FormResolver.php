<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedAttachment;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedLanguage;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedList;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedMapping;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedVariable;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use stdClass;

/**
 * Reads one owner's form as it would be built now. The single read for preview, validation, translation
 * and build: nothing else decides which module content, which choices or which text a form has.
 *
 * - Modules: the form's included selections in the form's order. An owner's replacement stands for a
 *   template module only while that module is replaceable; otherwise the template's content does.
 * - Lists: each list once, the template's choices in template order without the ones this owner hides,
 *   then this owner's own.
 * - Text: the owner's wording in a language, else the template's in that language. Never another language.
 * - Languages: the owner's selection, else the template's own.
 *
 * It writes nothing, takes no lock and authorises nothing: `Actions\ResolveFormDefinition` does. Every read
 * of owner content names this form's owner, so no other owner's content can reach the result. The number of
 * queries does not grow with the number of rows, choices or texts.
 */
class FormResolver
{
    private const array MEDIA_FIELDS = [TextField::Image, TextField::Audio, TextField::Video, TextField::BigImage];

    private Connection $database;

    private int $ownerId;

    public function resolve(Form $form): FormDefinition
    {
        $this->database = $form->getConnection();
        $this->ownerId = (int) $form->owner_id;

        $template = $form->template()->firstOrFail();
        $installed = $this->database->table('odk_languages')->orderBy('tag')->get(['id', 'tag', 'name'])->keyBy('id')->all();
        $languages = $this->languages($template, $installed);
        $templateDefaultId = $template->default_language_id === null ? null : (int) $template->default_language_id;
        $defaultAvailable = $templateDefaultId === null || array_any($languages, fn (ResolvedLanguage $language): bool => $language->id === $templateDefaultId);
        $default = array_find($languages, fn (ResolvedLanguage $language): bool => $language->id === $templateDefaultId) ?? ($languages[0] ?? null);

        [$modules, $baseVariantOf] = $this->modules($form);
        $storedRows = $this->storedRows($modules);
        $baseRowOf = $this->baseRows($storedRows, $baseVariantOf);

        $attachmentRows = $this->database->table('odk_template_attachments')->where('template_id', $template->getKey())->orderBy('id')->get()->keyBy('name')->all();
        $listIds = array_filter(array_map(fn (stdClass $row): ?int => $row->choice_list_id === null ? null : (int) $row->choice_list_id, $storedRows));

        foreach ($storedRows as $row) {
            $attachment = $row->attachment_name === null ? null : ($attachmentRows[$row->attachment_name] ?? null);

            if ($attachment !== null && $attachment->choice_list_id !== null) {
                $listIds[] = (int) $attachment->choice_list_id;
            }
        }

        $storedLists = $this->storedLists($template, array_values(array_unique($listIds)));
        $storedChoices = $this->storedChoices(array_keys($storedLists));
        $hidden = $this->hiddenChoiceIds(array_keys($storedChoices));

        $texts = new ResolvedTexts(
            $this->database,
            $this->ownerId,
            $languages,
            $templateDefaultId,
            rowIds: [...array_keys($storedRows), ...array_values($baseRowOf)],
            choiceIds: array_keys($storedChoices),
        );

        $moduleById = [];

        foreach ($modules as $module) {
            $moduleById[$module->variantId] = $module;
        }

        $rows = [];

        foreach ($storedRows as $id => $row) {
            $module = $moduleById[(int) $row->module_variant_id];
            [$baseType] = ResolvedRow::typeParts((string) $row->type);
            $isClosing = str_starts_with((string) $row->name, '__end:');

            $rows[] = new ResolvedRow(
                id: $id,
                moduleId: $module->moduleId,
                moduleKey: $module->key,
                name: (string) $row->name,
                type: (string) $row->type,
                baseType: $baseType,
                isClosing: $isClosing,
                path: (string) $row->path,
                columns: array_combine(self::columns(), array_map(fn (string $column): ?string => $row->{$column}, self::columns())),
                extra: json_decode((string) $row->extra, true) ?: [],
                listId: $row->choice_list_id !== null && isset($storedLists[(int) $row->choice_list_id]) ? (int) $row->choice_list_id : null,
                attachmentName: $row->attachment_name,
                texts: $isClosing ? [] : $texts->of(MorphAliases::aliasFor(SurveyRow::class), $id, $baseRowOf[$id] ?? $id),
            );
        }

        $lists = $this->lists($storedLists, $storedChoices, $hidden, $texts);
        $names = array_map(fn (ResolvedRow $row): string => $row->name, array_filter($rows, fn (ResolvedRow $row): bool => ! $row->isClosing));
        [$settings, $instanceNameDropped] = $this->settings($template, $form, $names);

        return new FormDefinition(
            formId: (int) $form->getKey(),
            ownerId: $this->ownerId,
            templateId: (int) $template->getKey(),
            templateRevisionId: $template->current_revision_id === null ? null : (int) $template->current_revision_id,
            title: (string) $form->title,
            centralFormId: (string) $form->central_form_id,
            languages: $languages,
            defaultLanguage: $default,
            defaultLanguageAvailable: $defaultAvailable,
            settings: $settings,
            instanceNameDropped: $instanceNameDropped,
            modules: $modules,
            rows: $rows,
            lists: $lists,
            attachments: $this->attachments($rows, $attachmentRows, $lists),
            mappings: $this->mappings($template, $rows, $modules),
        );
    }

    /** @return list<string> */
    private static function columns(): array
    {
        return ['relevant', 'constraint', 'calculation', 'required', 'read_only', 'default', 'repeat_count', 'appearance', 'parameters', 'choice_filter', 'trigger'];
    }

    /** Rows shared with every owner, and this owner's. */
    private function visible(Builder $query, string $column = 'owner_id'): Builder
    {
        return $query->where(fn (Builder $visible) => $visible->whereNull($column)->orWhere($column, $this->ownerId));
    }

    /**
     * The owner's languages in its order; with none, the template's: those its live content has text in,
     * the default first and the rest by tag.
     *
     * @param  array<int, stdClass>  $installed
     * @return list<ResolvedLanguage>
     */
    private function languages(Template $template, array $installed): array
    {
        $ids = $this->database->table('odk_owner_languages')
            ->where('owner_id', $this->ownerId)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('language_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($ids === []) {
            $ids = $this->templateLanguageIds($template, $installed);
        }

        $languages = [];

        foreach ($ids as $id) {
            if (isset($installed[$id])) {
                $languages[] = new ResolvedLanguage($id, (string) $installed[$id]->tag, (string) $installed[$id]->name);
            }
        }

        return $languages;
    }

    /**
     * @param  array<int, stdClass>  $installed  In tag order.
     * @return list<int>
     */
    private function templateLanguageIds(Template $template, array $installed): array
    {
        $rows = $this->database->table('odk_survey_rows as r')
            ->join('odk_module_variants as v', 'v.id', '=', 'r.module_variant_id')
            ->join('odk_modules as m', 'm.id', '=', 'v.module_id')
            ->where('m.template_id', $template->getKey())
            ->whereNull('m.owner_id')
            ->whereNull('v.owner_id')
            ->whereNull('m.retired_at')
            ->whereNull('r.retired_at')
            ->select('r.id');

        $choices = $this->database->table('odk_choices as c')
            ->join('odk_choice_lists as l', 'l.id', '=', 'c.choice_list_id')
            ->where('l.template_id', $template->getKey())
            ->whereNull('l.owner_id')
            ->whereNull('c.owner_id')
            ->whereNull('l.retired_at')
            ->whereNull('c.retired_at')
            ->select('c.id');

        $used = $this->database->table('odk_texts')
            ->whereNull('owner_id')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $ofRows) => $ofRows->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->whereIn('item_id', $rows))
                ->orWhere(fn (Builder $ofChoices) => $ofChoices->where('item_type', MorphAliases::aliasFor(Choice::class))->whereIn('item_id', $choices)))
            ->distinct()
            ->pluck('language_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $defaultId = $template->default_language_id === null ? null : (int) $template->default_language_id;
        $ids = $defaultId === null ? [] : [$defaultId];

        foreach (array_keys($installed) as $id) {
            if ($id !== $defaultId && in_array($id, $used, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The included, live modules in the form's order, each with the variant that stands for it.
     *
     * @return array{0: list<ResolvedModule>, 1: array<int, int>} The modules, and for each replacement's variant id the template variant it replaces.
     */
    private function modules(Form $form): array
    {
        $selected = $this->visible($this->database->table('odk_form_modules as fm')
            ->join('odk_modules as m', 'm.id', '=', 'fm.module_id')
            ->where('fm.form_id', $form->getKey())
            ->where('fm.included', true)
            ->where('m.template_id', $form->template_id)
            ->whereNull('m.retired_at'), 'm.owner_id')
            ->orderBy('fm.position')
            ->orderBy('fm.id')
            ->get(['m.id', 'm.key', 'm.label', 'm.owner_id', 'm.is_replaceable']);

        $variants = [];

        foreach ($this->visible($this->database->table('odk_module_variants')->whereIn('module_id', $selected->pluck('id')->all()))->get() as $variant) {
            $variants[(int) $variant->module_id][$variant->owner_id === null ? 'template' : 'owner'] = $variant;
        }

        $modules = [];
        $baseVariantOf = [];

        foreach ($selected as $module) {
            $ofTemplate = $variants[(int) $module->id]['template'] ?? null;
            $ofOwner = $variants[(int) $module->id]['owner'] ?? null;
            $isOwn = $module->owner_id !== null;

            // A fixed module keeps the template's content whatever an owner has stored for it (L21).
            $variant = match (true) {
                $isOwn => $ofOwner ?? $ofTemplate,
                $ofOwner !== null && (bool) $module->is_replaceable => $ofOwner,
                default => $ofTemplate,
            };

            if ($variant === null) {
                continue;
            }

            $isReplacement = ! $isOwn && $variant === $ofOwner;

            if ($isReplacement && $ofTemplate !== null) {
                $baseVariantOf[(int) $variant->id] = (int) $ofTemplate->id;
            }

            $modules[] = new ResolvedModule(
                moduleId: (int) $module->id,
                key: (string) $module->key,
                label: (string) $module->label,
                variantId: (int) $variant->id,
                source: match (true) {
                    $isOwn => ResolvedModule::OWN,
                    $isReplacement => ResolvedModule::REPLACEMENT,
                    default => ResolvedModule::TEMPLATE,
                },
                managedBy: $variant->managed_by === null ? null : ManagedBy::from((string) $variant->managed_by),
                baseChanged: $isReplacement && $ofTemplate !== null && $variant->base_content_hash !== $ofTemplate->content_hash,
                contentHash: $variant->content_hash,
            );
        }

        return [$modules, $baseVariantOf];
    }

    /**
     * The live rows of the modules' variants, in form order.
     *
     * @param  list<ResolvedModule>  $modules
     * @return array<int, stdClass> By row id.
     */
    private function storedRows(array $modules): array
    {
        $byVariant = $this->database->table('odk_survey_rows')
            ->whereIn('module_variant_id', array_map(fn (ResolvedModule $module): int => $module->variantId, $modules))
            ->whereNull('retired_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('module_variant_id');

        $rows = [];

        foreach ($modules as $module) {
            foreach ($byVariant->get($module->variantId, []) as $row) {
                $rows[(int) $row->id] = $row;
            }
        }

        return $rows;
    }

    /**
     * For each row of a replacement, the template's row of the same name in the module it replaces: the
     * source an owner's text on the replacement row was written against.
     *
     * @param  array<int, stdClass>  $storedRows
     * @param  array<int, int>  $baseVariantOf
     * @return array<int, int> Replacement row id => template row id.
     */
    private function baseRows(array $storedRows, array $baseVariantOf): array
    {
        if ($baseVariantOf === []) {
            return [];
        }

        $baseIds = [];

        foreach ($this->database->table('odk_survey_rows')->whereIn('module_variant_id', array_values($baseVariantOf))->get(['id', 'module_variant_id', 'name']) as $base) {
            $baseIds[(int) $base->module_variant_id][(string) $base->name] = (int) $base->id;
        }

        $baseRowOf = [];

        foreach ($storedRows as $id => $row) {
            $baseVariant = $baseVariantOf[(int) $row->module_variant_id] ?? null;

            if ($baseVariant !== null && isset($baseIds[$baseVariant][(string) $row->name])) {
                $baseRowOf[$id] = $baseIds[$baseVariant][(string) $row->name];
            }
        }

        return $baseRowOf;
    }

    /**
     * @param  list<int>  $listIds
     * @return array<int, stdClass>
     */
    private function storedLists(Template $template, array $listIds): array
    {
        return $this->visible($this->database->table('odk_choice_lists')->whereIn('id', $listIds)->where('template_id', $template->getKey()))
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<int>  $listIds
     * @return array<int, stdClass> By choice id, in position order.
     */
    private function storedChoices(array $listIds): array
    {
        return $this->visible($this->database->table('odk_choices')->whereIn('choice_list_id', $listIds))
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<int>  $choiceIds
     * @return array<int, true>
     */
    private function hiddenChoiceIds(array $choiceIds): array
    {
        return array_fill_keys(
            $this->database->table('odk_hidden_choices')->where('owner_id', $this->ownerId)->whereIn('choice_id', $choiceIds)->pluck('choice_id')->map(fn (mixed $id): int => (int) $id)->all(),
            true,
        );
    }

    /**
     * @param  array<int, stdClass>  $storedLists
     * @param  array<int, stdClass>  $storedChoices
     * @param  array<int, true>  $hidden
     * @return array<int, ResolvedList>
     */
    private function lists(array $storedLists, array $storedChoices, array $hidden, ResolvedTexts $texts): array
    {
        $ofTemplate = [];
        $ofOwner = [];
        $leftOut = [];

        foreach ($storedChoices as $id => $choice) {
            $list = $storedLists[(int) $choice->choice_list_id];
            $isOwners = $choice->owner_id !== null || $list->owner_id !== null;

            // A list that left the template was retired with its choices, and is kept whole for what still uses it.
            if (! $isOwners && $choice->retired_at !== null && $list->retired_at === null) {
                continue;
            }

            if (! $isOwners && isset($hidden[$id])) {
                $leftOut[(int) $list->id][] = ['id' => $id, 'name' => (string) $choice->name, 'filterKey' => (string) $choice->filter_key];

                continue;
            }

            $resolved = new ResolvedChoice(
                id: $id,
                name: (string) $choice->name,
                filterKey: (string) $choice->filter_key,
                origin: $isOwners ? ResolvedText::OWNER : ResolvedText::TEMPLATE,
                extra: json_decode((string) $choice->extra, true) ?: [],
                texts: $texts->of(MorphAliases::aliasFor(Choice::class), $id, $id),
            );

            if ($isOwners) {
                $ofOwner[(int) $list->id][] = $resolved;
            } else {
                $ofTemplate[(int) $list->id][] = $resolved;
            }
        }

        $lists = [];

        foreach ($storedLists as $id => $list) {
            $lists[$id] = new ResolvedList(
                id: $id,
                listName: (string) $list->list_name,
                ownedByOwner: $list->owner_id !== null,
                retired: $list->retired_at !== null,
                extraFields: json_decode((string) $list->extra_fields, true) ?: [],
                choices: [...($ofTemplate[$id] ?? []), ...($ofOwner[$id] ?? [])],
                hidden: $leftOut[$id] ?? [],
            );
        }

        return $lists;
    }

    /**
     * The template's settings as this form has them. `instance_name` is kept only when every question it
     * names is in the form; otherwise ODK's default is used.
     *
     * @param  list<string>  $questionNames
     * @return array{0: array<string, string>, 1: bool}
     */
    private function settings(Template $template, Form $form, array $questionNames): array
    {
        $settings = array_map(strval(...), $template->settings ?? []);
        unset($settings['version'], $settings['default_language']);

        $settings['form_title'] = (string) $form->title;
        $settings['form_id'] = (string) $form->central_form_id;

        $dropped = false;

        if (isset($settings['instance_name']) && array_diff(References::in($settings['instance_name']), $questionNames) !== []) {
            unset($settings['instance_name']);
            $dropped = true;
        }

        return [$settings, $dropped];
    }

    /**
     * Only what the form refers to: a file a question reads from, and a media file a text names.
     *
     * @param  list<ResolvedRow>  $rows
     * @param  array<string, stdClass>  $definitions  The template's attachment definitions by name.
     * @param  array<int, ResolvedList>  $lists
     * @return array<string, ResolvedAttachment>
     */
    private function attachments(array $rows, array $definitions, array $lists): array
    {
        $referencedBy = [];

        foreach ($rows as $row) {
            if ($row->attachmentName !== null) {
                $referencedBy[$row->attachmentName][$row->name] = true;
            }

            foreach (self::MEDIA_FIELDS as $field) {
                foreach ($row->texts[$field->value] ?? [] as $text) {
                    if (! $text->isBlank()) {
                        $referencedBy[$text->text][$row->name] = true;
                    }
                }
            }
        }

        foreach ($lists as $list) {
            foreach ($list->choices as $choice) {
                foreach (self::MEDIA_FIELDS as $field) {
                    foreach ($choice->texts[$field->value] ?? [] as $text) {
                        if (! $text->isBlank()) {
                            $referencedBy[$text->text]["{$list->listName}/{$choice->name}"] = true;
                        }
                    }
                }
            }
        }

        $fileIds = [];

        foreach ($referencedBy as $name => $by) {
            $definition = $definitions[$name] ?? null;

            if ($definition !== null && $definition->source === AttachmentSource::File->value) {
                $fileIds[] = (int) $definition->id;
            }
        }

        $stored = $fileIds === [] ? [] : array_fill_keys(
            StoredMedia::query()
                ->where('model_type', MorphAliases::aliasFor(TemplateAttachment::class))
                ->whereIn('model_id', $fileIds)
                ->where('collection_name', TemplateAttachment::FILE_COLLECTION)
                ->pluck('model_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all(),
            true,
        );

        $attachments = [];

        foreach ($referencedBy as $name => $by) {
            $definition = $definitions[$name] ?? null;
            $source = $definition === null ? null : AttachmentSource::from((string) $definition->source);
            $listId = $definition !== null && $definition->choice_list_id !== null && isset($lists[(int) $definition->choice_list_id]) ? (int) $definition->choice_list_id : null;

            $attachments[(string) $name] = new ResolvedAttachment(
                name: (string) $name,
                source: $source,
                attachmentId: $definition === null ? null : (int) $definition->id,
                listId: $listId,
                entityListName: $definition?->entity_list_name,
                available: match ($source) {
                    AttachmentSource::File => isset($stored[(int) $definition->id]),
                    AttachmentSource::ChoiceList => $listId !== null && ! $lists[$listId]->retired,
                    default => false,
                },
                referencedBy: array_map(strval(...), array_keys($by)),
            );
        }

        return $attachments;
    }

    /**
     * The data table for the root and for each repeat of the form, and where each answer lands in it. The
     * owner's mapping of a path comes before the template's. Nothing is created: a path with no table and a
     * question with no variable are described, for the build to make.
     *
     * @param  list<ResolvedRow>  $rows
     * @param  list<ResolvedModule>  $modules
     * @return array<string, ResolvedMapping>
     */
    private function mappings(Template $template, array $rows, array $modules): array
    {
        $sourceOf = [];

        foreach ($modules as $module) {
            $sourceOf[$module->moduleId] = $module->source;
        }

        /** @var array<string, bool> $paths Path => whether the repeat is the owner's own. */
        $paths = ['' => false];

        foreach ($rows as $row) {
            if ($row->isRepeat()) {
                $paths["{$row->path}/{$row->name}"] = $sourceOf[$row->moduleId] !== ResolvedModule::TEMPLATE;
            }
        }

        $mapped = [];

        foreach ($this->visible($this->database->table('odk_data_mappings')->where('template_id', $template->getKey()))->orderBy('owner_key')->get() as $mapping) {
            // The template's first, then the owner's over it.
            $mapped[(string) $mapping->path] = $mapping;
        }

        $tableIds = array_values(array_unique(array_map(fn (stdClass $mapping): int => (int) $mapping->data_table_id, array_intersect_key($mapped, $paths))));
        $tables = $this->database->table('odk_data_tables')->whereIn('id', $tableIds)->get(['id', 'name', 'owner_id'])->keyBy('id')->all();
        $variables = [];

        foreach ($this->visible($this->database->table('odk_variables')->whereIn('data_table_id', $tableIds))->orderBy('owner_key')->get(['id', 'data_table_id', 'name', 'type']) as $variable) {
            $variables[(int) $variable->data_table_id][(string) $variable->name] = $variable;
        }

        $landing = array_fill_keys(array_keys($paths), []);

        foreach ($rows as $row) {
            if (! $row->holdsAnswer()) {
                continue;
            }

            $path = self::repeatPathOf($row->path, $paths);
            $tableId = isset($mapped[$path]) ? (int) $mapped[$path]->data_table_id : null;
            $variable = $tableId === null ? null : ($variables[$tableId][$row->name] ?? null);

            $landing[$path][] = new ResolvedVariable(
                name: $row->name,
                type: $row->baseType,
                variableId: $variable === null ? null : (int) $variable->id,
                existingType: $variable === null ? null : (string) $variable->type,
                shared: $sourceOf[$row->moduleId] === ResolvedModule::TEMPLATE,
                listId: $row->listId,
            );
        }

        $mappings = [];

        foreach ($paths as $path => $ownerRepeat) {
            $mapping = $mapped[$path] ?? null;
            $table = $mapping === null ? null : ($tables[(int) $mapping->data_table_id] ?? null);

            $mappings[$path] = new ResolvedMapping(
                path: $path,
                dataTableId: $table === null ? null : (int) $table->id,
                dataTableName: $table === null ? null : (string) $table->name,
                tableOwnerId: $table === null || $table->owner_id === null ? null : (int) $table->owner_id,
                origin: match (true) {
                    $mapping === null => null,
                    $mapping->owner_id !== null => ResolvedMapping::OWNER,
                    default => ResolvedMapping::TEMPLATE,
                },
                ownerRepeat: $ownerRepeat,
                variables: $landing[$path],
            );
        }

        return $mappings;
    }

    /**
     * The path of the nearest repeat that encloses a row at `$path`, else the root.
     *
     * @param  array<string, bool>  $repeatPaths
     */
    private static function repeatPathOf(string $path, array $repeatPaths): string
    {
        while ($path !== '') {
            if (isset($repeatPaths[$path])) {
                return $path;
            }

            $path = substr($path, 0, (int) strrpos($path, '/'));
        }

        return '';
    }
}

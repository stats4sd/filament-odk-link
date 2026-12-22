<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

/**
 * One owner's form as it would be built now: the single description that preview, validation, translation
 * and build all read. It holds values only, and reading it changes nothing.
 */
final readonly class FormDefinition
{
    /**
     * @param  list<ResolvedLanguage>  $languages  In the form's order.
     * @param  ?ResolvedLanguage  $defaultLanguage  Null only when the form has no language at all.
     * @param  bool  $defaultLanguageAvailable  False when the template's default language is not one of the form's.
     * @param  array<string, string>  $settings  The template's settings with this form's title and id, without `version`.
     * @param  bool  $instanceNameDropped  The template's `instance_name` names a question this form does not have.
     * @param  list<ResolvedModule>  $modules  The included modules, in form order.
     * @param  list<ResolvedRow>  $rows  Every row of those modules, in form order.
     * @param  array<int, ResolvedList>  $lists  By list id: every list a row or an attachment uses.
     * @param  array<string, ResolvedAttachment>  $attachments  By file name.
     * @param  array<string, ResolvedMapping>  $mappings  By path, the root first.
     */
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $templateId,
        public ?int $templateRevisionId,
        public string $title,
        public string $centralFormId,
        public array $languages,
        public ?ResolvedLanguage $defaultLanguage,
        public bool $defaultLanguageAvailable,
        public array $settings,
        public bool $instanceNameDropped,
        public array $modules,
        public array $rows,
        public array $lists,
        public array $attachments,
        public array $mappings,
    ) {}

    /** @return list<string> */
    public function languageTags(): array
    {
        return array_map(fn (ResolvedLanguage $language): string => $language->tag, $this->languages);
    }

    /** @return list<ResolvedRow> The rows that are not structure: everything with a name of its own. */
    public function questions(): array
    {
        return array_values(array_filter($this->rows, fn (ResolvedRow $row): bool => ! $row->isClosing));
    }

    /** @return list<string> */
    public function questionNames(): array
    {
        return array_map(fn (ResolvedRow $row): string => $row->name, $this->questions());
    }

    public function row(string $name): ?ResolvedRow
    {
        return array_find($this->rows, fn (ResolvedRow $row): bool => $row->name === $name);
    }

    public function module(string $key): ?ResolvedModule
    {
        return array_find($this->modules, fn (ResolvedModule $module): bool => $module->key === $key);
    }

    /** The list of that name. An owner's list and a template's can share a name only as a reported collision; the template's is returned first. */
    public function list(string $listName): ?ResolvedList
    {
        $lists = array_filter($this->lists, fn (ResolvedList $list): bool => $list->listName === $listName);
        usort($lists, fn (ResolvedList $a, ResolvedList $b): int => $a->ownedByOwner <=> $b->ownedByOwner);

        return $lists[0] ?? null;
    }

    /** @return list<ResolvedRow> */
    public function rowsOf(string $moduleKey): array
    {
        return array_values(array_filter($this->rows, fn (ResolvedRow $row): bool => $row->moduleKey === $moduleKey));
    }
}

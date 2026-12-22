<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedLanguage;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedList;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;

/**
 * The only serialised form of a resolved form: what a build records of the form it was made from. The
 * workbook is written from it, a submission of its version is read with it, and an export takes its headings
 * from it. Everything that has an order is a list.
 */
final class ManifestBuilder
{
    /** The shape version, under the key `manifest`. */
    public const int VERSION = 1;

    /**
     * @param  list<BuildAttachment>  $attachments
     * @param  list<string>  $warnings  The warning codes of the validation, for the record.
     * @return array<string, mixed>
     */
    public function build(FormDefinition $definition, array $attachments, array $warnings = []): array
    {
        return [
            'manifest' => self::VERSION,
            'form' => [
                'id' => $definition->formId,
                'owner_id' => $definition->ownerId,
                'template_id' => $definition->templateId,
                'template_revision_id' => $definition->templateRevisionId,
                'central_form_id' => $definition->centralFormId,
                'title' => $definition->title,
            ],
            'languages' => array_map(
                fn (ResolvedLanguage $language): array => ['id' => $language->id, 'tag' => $language->tag, 'name' => $language->name],
                $definition->languages,
            ),
            'default_language' => $definition->defaultLanguage?->tag,
            'settings' => $definition->settings,
            'modules' => array_map(fn (ResolvedModule $module): array => [
                'module_id' => $module->moduleId,
                'key' => $module->key,
                'label' => $module->label,
                'variant_id' => $module->variantId,
                'source' => $module->source,
                'managed_by' => $module->managedBy?->value,
                'content_hash' => $module->contentHash,
            ], $definition->modules),
            'rows' => array_map(fn (ResolvedRow $row): array => [
                'id' => $row->id,
                'module_key' => $row->moduleKey,
                'name' => $row->name,
                'type' => $row->type,
                'base_type' => $row->baseType,
                'closing' => $row->isClosing,
                'path' => $row->path,
                'columns' => $row->columns,
                'extra' => $row->extra,
                'list' => $row->listId === null ? null : $definition->lists[$row->listId]->listName,
                'attachment' => $row->attachmentName,
                'texts' => self::texts($row->texts),
            ], $definition->rows),
            'choice_lists' => array_map(self::list(...), self::listsInOrderOfUse($definition)),
            'attachments' => array_map(fn (BuildAttachment $attachment): array => [
                'name' => $attachment->name,
                'source' => $attachment->source->value,
                'delivery' => $attachment->delivery->value,
                'sha256' => $attachment->sha256,
                'md5' => $attachment->md5,
                'bytes' => $attachment->bytes,
                'list' => $attachment->listName,
            ], $attachments),
            'warnings' => array_values($warnings),
        ];
    }

    /**
     * Every list of the form, in the order its rows first use it, directly or through a file.
     *
     * @return list<ResolvedList>
     */
    private static function listsInOrderOfUse(FormDefinition $definition): array
    {
        $ordered = [];

        foreach ($definition->rows as $row) {
            $ids = [$row->listId];

            if ($row->attachmentName !== null) {
                $ids[] = ($definition->attachments[$row->attachmentName] ?? null)?->listId;
            }

            foreach ($ids as $id) {
                if ($id !== null && isset($definition->lists[$id])) {
                    $ordered[$id] ??= $definition->lists[$id];
                }
            }
        }

        foreach ($definition->lists as $id => $list) {
            $ordered[$id] ??= $list;
        }

        return array_values($ordered);
    }

    /** @return array<string, mixed> */
    private static function list(ResolvedList $list): array
    {
        return [
            'id' => $list->id,
            'list_name' => $list->listName,
            'owner' => $list->ownedByOwner,
            'extra_fields' => $list->extraFields,
            'choices' => array_map(fn (ResolvedChoice $choice): array => [
                'id' => $choice->id,
                'name' => $choice->name,
                'filter_key' => $choice->filterKey,
                'origin' => $choice->origin,
                'extra' => $choice->extra,
                'texts' => self::texts($choice->texts),
            ], $list->choices),
            'hidden' => array_map(
                fn (array $hidden): array => ['id' => $hidden['id'], 'name' => $hidden['name'], 'filter_key' => $hidden['filterKey']],
                $list->hidden,
            ),
        ];
    }

    /**
     * The texts an item shows, field => language tag => text. A blank text is the same as none: it is a
     * blank cell either way.
     *
     * @param  array<string, array<string, ResolvedText>>  $texts
     * @return array<string, array<string, string>>
     */
    private static function texts(array $texts): array
    {
        $shown = [];

        foreach ($texts as $field => $byLanguage) {
            foreach ($byLanguage as $tag => $text) {
                if (! $text->isBlank()) {
                    $shown[$field][$tag] = $text->text;
                }
            }
        }

        return $shown;
    }
}

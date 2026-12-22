<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedMapping;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedVariable;
use Stats4sd\OdkLink\Core\Imports\Template\Canonical;

/**
 * Everything a build is made from, in memory: the manifest, the frozen mapping, the two hashes that say
 * whether a build of these inputs already exists, and the files.
 *
 * The input hash covers what reaches ODK Central (languages, settings, rows, choices, text, the bytes of
 * each file) and nothing else: no id, no time, no revision, no build number or version, no module key, and
 * not where a text came from. So an unchanged form, an identical re-import and an owner's copy of the
 * template's content all give the hash they gave before. The mapping hash covers where the answers go.
 */
final readonly class BuildInputs
{
    private const string INPUT_PREFIX = "odk-link-build/1\n";

    private const string MAPPING_PREFIX = "odk-link-mapping/1\n";

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<array{path: string, data_table_id: ?int, data_table_name: ?string, owner_repeat: bool, variables: list<array{name: string, variable_id: ?int, type: string, list_name: ?string}>}>  $mapping  The root first.
     * @param  list<BuildAttachment>  $attachments
     */
    private function __construct(
        public array $manifest,
        public array $mapping,
        public string $inputHash,
        public string $mappingHash,
        public array $attachments,
    ) {}

    /**
     * @param  list<BuildAttachment>  $attachments
     * @param  list<string>  $warnings  The warning codes of the validation, kept in the manifest and in no hash.
     */
    public static function of(FormDefinition $definition, array $attachments, array $warnings = []): self
    {
        $manifest = (new ManifestBuilder)->build($definition, $attachments, $warnings);
        $mapping = self::frozenMapping($definition);

        return new self($manifest, $mapping, self::inputHashOf($manifest), self::mappingHashOf($mapping), array_values($attachments));
    }

    /**
     * The input hash of a manifest. The parts are made canonical before they are hashed, so a manifest read
     * back from its JSON column, whose object keys MySQL has reordered, gives the hash it was stored with.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function inputHashOf(array $manifest): string
    {
        $settings = $manifest['settings'] ?? [];
        unset($settings['version']);

        $attachments = array_map(
            fn (array $attachment): array => [$attachment['name'], $attachment['delivery'], $attachment['sha256']],
            $manifest['attachments'] ?? [],
        );
        usort($attachments, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return hash('sha256', self::INPUT_PREFIX . Canonical::json([
            'languages' => array_map(fn (array $language): array => [$language['tag'], $language['name']], $manifest['languages'] ?? []),
            'default_language' => $manifest['default_language'] ?? null,
            'settings' => $settings,
            'rows' => array_map(fn (array $row): array => [
                $row['closing'] ? '' : $row['name'],
                $row['closing'] ? XlsformWriter::closingType($row['base_type']) : $row['type'],
                $row['path'],
                $row['columns'],
                $row['extra'],
                $row['list'],
                $row['attachment'],
                $row['texts'],
            ], $manifest['rows'] ?? []),
            'lists' => array_map(fn (array $list): array => [
                $list['list_name'],
                $list['extra_fields'],
                array_map(fn (array $choice): array => [$choice['name'], $choice['filter_key'], $choice['extra'], $choice['texts']], $list['choices']),
            ], $manifest['choice_lists'] ?? []),
            'attachments' => $attachments,
        ]));
    }

    /**
     * @param  list<array{path: string, data_table_id: ?int, variables: list<array{name: string, variable_id: ?int, type: string, list_name: ?string}>}>  $mapping
     */
    public static function mappingHashOf(array $mapping): string
    {
        $paths = array_map(function (array $path): array {
            $variables = array_map(
                fn (array $variable): array => [
                    $variable['name'],
                    $variable['variable_id'] === null ? null : (int) $variable['variable_id'],
                    $variable['type'],
                    $variable['list_name'],
                ],
                $path['variables'],
            );
            usort($variables, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

            return [$path['path'], $path['data_table_id'] === null ? null : (int) $path['data_table_id'], $variables];
        }, $mapping);

        usort($paths, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return hash('sha256', self::MAPPING_PREFIX . Canonical::json($paths));
    }

    /** @return list<array{path: string, data_table_id: ?int, data_table_name: ?string, owner_repeat: bool, variables: list<array{name: string, variable_id: ?int, type: string, list_name: ?string}>}> */
    private static function frozenMapping(FormDefinition $definition): array
    {
        return array_values(array_map(fn (ResolvedMapping $mapping): array => [
            'path' => $mapping->path,
            'data_table_id' => $mapping->dataTableId,
            'data_table_name' => $mapping->dataTableName,
            'owner_repeat' => $mapping->ownerRepeat,
            'variables' => array_map(fn (ResolvedVariable $variable): array => [
                'name' => $variable->name,
                'variable_id' => $variable->variableId,
                'type' => $variable->type,
                'list_name' => $variable->listId === null ? null : ($definition->lists[$variable->listId] ?? null)?->listName,
            ], $mapping->variables),
        ], $definition->mappings));
    }
}

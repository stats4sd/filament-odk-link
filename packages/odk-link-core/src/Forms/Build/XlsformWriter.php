<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Writes the XLSForm workbook of a build from its manifest. It reads no model, runs no query and asks no
 * clock, so the stored workbook is exactly what the manifest says and can be written again from it.
 *
 * PhpSpreadsheet's writer is used directly: Laravel Excel's export concerns follow the host's
 * `config/excel.php`, and the workbook must be the same on every host. Every cell is written as a string, so
 * `0`, `007`, a long number and a value that starts with `=` reach ODK Central as authored. No style, no
 * column width, no formula.
 *
 * A text the form does not have is a blank cell, never another language's. The module key and the internal
 * names of closing rows are not written.
 */
final class XlsformWriter
{
    /** The text columns in the order they are written, by the field name the manifest keeps them under. */
    private const array TEXT_COLUMNS = [
        'label' => 'label',
        'hint' => 'hint',
        'guidance_hint' => 'guidance_hint',
        'constraint_message' => 'constraint_message',
        'required_message' => 'required_message',
        'image' => 'media::image',
        'audio' => 'media::audio',
        'video' => 'media::video',
        'big_image' => 'media::big-image',
    ];

    private const array EXPRESSION_COLUMNS = [
        'relevant', 'constraint', 'calculation', 'required', 'read_only', 'default', 'repeat_count', 'appearance', 'parameters', 'choice_filter', 'trigger',
    ];

    /** The settings written first, in this order. Every other key of the template's settings follows, sorted. */
    private const array SETTINGS_FIRST = ['form_title', 'form_id', 'version', 'default_language', 'instance_name', 'allow_choice_duplicates'];

    private const array LIST_TYPES = ['select_one', 'select_multiple', 'rank'];

    /**
     * @param  array<string, mixed>  $manifest  As `ManifestBuilder` made it, or as read back from the build.
     * @param  string  $version  The build's `central_version`.
     */
    public function write(array $manifest, string $version, string $path): void
    {
        $workbook = new Spreadsheet;
        $workbook->removeSheetByIndex(0);
        $workbook->getProperties()->setCreator('')->setLastModifiedBy('')->setCreated(0)->setModified(0);

        try {
            $this->fill($workbook, 'survey', ...$this->survey($manifest));
            $this->fill($workbook, 'choices', ...$this->choices($manifest));
            $this->fill($workbook, 'settings', ...$this->settings($manifest, $version));

            (new Xlsx($workbook))->setPreCalculateFormulas(false)->save($path);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    /** What a closing row is written as: `end group` or `end repeat`. */
    public static function closingType(string $baseType): string
    {
        return $baseType === 'end_repeat' ? 'end repeat' : 'end group';
    }

    /** A language as a column heading and as `default_language` name it: one method, so they cannot differ. */
    public static function languageName(array $language): string
    {
        return "{$language['name']} ({$language['tag']})";
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<?string>>  $rows  Each as wide as the headers; null is a blank cell.
     */
    private function fill(Spreadsheet $workbook, string $title, array $headers, array $rows): void
    {
        $sheet = $workbook->createSheet();
        $sheet->setTitle($title);

        $this->writeRow($sheet, 1, $headers);

        foreach ($rows as $index => $row) {
            $this->writeRow($sheet, $index + 2, $row);
        }
    }

    /** @param  list<?string>  $values */
    private function writeRow(Worksheet $sheet, int $number, array $values): void
    {
        foreach ($values as $index => $value) {
            if ($value !== null && $value !== '') {
                $sheet->setCellValueExplicit([$index + 1, $number], $value, DataType::TYPE_STRING);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{0: list<string>, 1: list<list<?string>>}
     */
    private function survey(array $manifest): array
    {
        $rows = $manifest['rows'] ?? [];
        $languages = $manifest['languages'] ?? [];
        $textFields = $this->textFieldsUsed($rows);
        $expressions = array_values(array_filter(
            self::EXPRESSION_COLUMNS,
            fn (string $column): bool => array_any($rows, fn (array $row): bool => self::hasValue($row['columns'][$column] ?? null)),
        ));
        $extras = $this->extraHeaders(array_map(fn (array $row): array => $row['extra'] ?? [], $rows));

        $headers = ['type', 'name', ...$this->textHeaders($textFields, $languages), ...$expressions, ...$extras];
        $written = [];

        foreach ($rows as $row) {
            $extra = array_column($row['extra'] ?? [], 'value', 'header');

            $written[] = [
                $row['closing'] ? self::closingType($row['base_type']) : $row['type'],
                $row['closing'] ? null : $row['name'],
                ...$this->textCells($row['texts'] ?? [], $textFields, $languages),
                ...array_map(fn (string $column): ?string => $row['columns'][$column] ?? null, $expressions),
                ...array_map(fn (string $header): ?string => isset($extra[$header]) ? (string) $extra[$header] : null, $extras),
            ];
        }

        return [$headers, $written];
    }

    /**
     * Each list a `select_one`, `select_multiple` or `rank` row uses, once, in order of first use. A list
     * only a file uses is a CSV, not a sheet row.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{0: list<string>, 1: list<list<?string>>}
     */
    private function choices(array $manifest): array
    {
        $byName = array_column($manifest['choice_lists'] ?? [], null, 'list_name');
        $lists = [];

        foreach ($manifest['rows'] ?? [] as $row) {
            $name = $row['list'] ?? null;

            if ($name !== null && isset($byName[$name]) && in_array($row['base_type'], self::LIST_TYPES, true)) {
                $lists[$name] ??= $byName[$name];
            }
        }

        $languages = $manifest['languages'] ?? [];
        $choices = array_merge(...array_values(array_map(fn (array $list): array => $list['choices'], $lists)));
        $textFields = $this->textFieldsUsed($choices);
        $extras = array_values(array_unique(array_merge(...array_values(array_map(fn (array $list): array => $list['extra_fields'] ?? [], $lists)))));

        $headers = ['list_name', 'name', ...$this->textHeaders($textFields, $languages), ...$extras];
        $written = [];

        foreach ($lists as $name => $list) {
            foreach ($list['choices'] as $choice) {
                $extra = array_column($choice['extra'] ?? [], 'value', 'header');

                $written[] = [
                    (string) $name,
                    $choice['name'],
                    ...$this->textCells($choice['texts'] ?? [], $textFields, $languages),
                    ...array_map(fn (string $header): ?string => isset($extra[$header]) ? (string) $extra[$header] : null, $extras),
                ];
            }
        }

        return [$headers, $written];
    }

    /**
     * One row. The form id and the title are the form's own; `allow_choice_duplicates` is always `yes`,
     * because a cascade repeats names. A setting with no value is left out.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{0: list<string>, 1: list<list<?string>>}
     */
    private function settings(array $manifest, string $version): array
    {
        $default = array_find($manifest['languages'] ?? [], fn (array $language): bool => $language['tag'] === ($manifest['default_language'] ?? null));

        $settings = array_map(strval(...), $manifest['settings'] ?? []);
        $settings['form_title'] = (string) ($manifest['form']['title'] ?? '');
        $settings['form_id'] = (string) ($manifest['form']['central_form_id'] ?? '');
        $settings['version'] = $version;
        $settings['allow_choice_duplicates'] = 'yes';

        unset($settings['default_language']);

        if ($default !== null) {
            $settings['default_language'] = self::languageName($default);
        }

        $others = array_values(array_diff(array_keys($settings), self::SETTINGS_FIRST));
        sort($others, SORT_STRING);

        $keys = array_values(array_filter(
            [...self::SETTINGS_FIRST, ...$others],
            fn (string $key): bool => self::hasValue($settings[$key] ?? null),
        ));

        return [$keys, [array_map(fn (string $key): string => $settings[$key], $keys)]];
    }

    /**
     * The text fields that hold a text in at least one of the items, in the order they are written.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    private function textFieldsUsed(array $items): array
    {
        return array_values(array_filter(
            array_keys(self::TEXT_COLUMNS),
            fn (string $field): bool => array_any($items, fn (array $item): bool => array_any($item['texts'][$field] ?? [], self::hasValue(...))),
        ));
    }

    /**
     * @param  list<string>  $fields
     * @param  list<array{tag: string, name: string}>  $languages
     * @return list<string>
     */
    private function textHeaders(array $fields, array $languages): array
    {
        $headers = [];

        foreach ($fields as $field) {
            foreach ($languages as $language) {
                $headers[] = self::TEXT_COLUMNS[$field] . '::' . self::languageName($language);
            }
        }

        return $headers;
    }

    /**
     * @param  array<string, array<string, string>>  $texts
     * @param  list<string>  $fields
     * @param  list<array{tag: string, name: string}>  $languages
     * @return list<?string>
     */
    private function textCells(array $texts, array $fields, array $languages): array
    {
        $cells = [];

        foreach ($fields as $field) {
            foreach ($languages as $language) {
                $cells[] = $texts[$field][$language['tag']] ?? null;
            }
        }

        return $cells;
    }

    /**
     * Every other column, by its original heading, in order of first appearance.
     *
     * @param  list<list<array{header: string, value: string}>>  $extras
     * @return list<string>
     */
    private function extraHeaders(array $extras): array
    {
        $headers = [];

        foreach ($extras as $extra) {
            foreach ($extra as $cell) {
                $headers[(string) $cell['header']] = true;
            }
        }

        return array_map(strval(...), array_keys($headers));
    }

    private static function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }
}

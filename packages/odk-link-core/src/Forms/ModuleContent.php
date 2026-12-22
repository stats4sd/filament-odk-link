<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;

/**
 * The whole content of one module variant: its survey rows in order. A value, with no database behind it.
 *
 * It is what a host hands over to replace a module, what a workbook's module is turned into, and what a
 * stored variant is read back as, so the three can be compared by `hash()`. The hash follows the recipe of
 * the template's content hash.
 */
final readonly class ModuleContent
{
    private const string NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.\-]*$/D';

    private const array FILE_TYPES = ['select_one_from_file', 'select_multiple_from_file'];

    private const array EXTERNAL_TYPES = ['csv-external' => 'csv', 'xml-external' => 'xml'];

    /** @var list<array{row: ModuleRow, name: string, baseType: string, isClosing: bool, path: string, position: int, listName: ?string, attachmentName: ?string}> */
    public array $rows;

    /** @var list<array{reason: string, params: array<string, scalar>}> Faults of the structure itself, found while walking it. */
    private array $structureProblems;

    /** @param  list<ModuleRow>  $rows */
    public function __construct(array $rows)
    {
        $normalised = [];
        $problems = [];
        $open = [];

        foreach (array_values($rows) as $index => $row) {
            [$baseType, $arguments] = ResolvedRow::typeParts($row->type);
            $isClosing = in_array($baseType, ['end_group', 'end_repeat'], true);
            $path = $open === [] ? '' : '/' . implode('/', array_column($open, 'name'));
            $name = $row->name;

            if ($isClosing) {
                $opener = array_pop($open);

                if ($opener === null || $opener['closes'] !== $baseType) {
                    $problems[] = ['reason' => OwnerContentRefused::CONTENT_UNBALANCED, 'params' => ['position' => $index + 1]];
                }

                $name = ParsedSurveyRow::CLOSING_PREFIX . ($opener['name'] ?? '');
                $path = $opener['path'] ?? $path;
            }

            $normalised[] = [
                'row' => $row,
                'name' => $name,
                'baseType' => $baseType,
                'isClosing' => $isClosing,
                'path' => $path,
                'position' => $index + 1,
                'listName' => in_array($baseType, ResolvedRow::LIST_TYPES, true) ? ($arguments[0] ?? null) : null,
                'attachmentName' => match (true) {
                    in_array($baseType, self::FILE_TYPES, true) => $arguments[0] ?? null,
                    isset(self::EXTERNAL_TYPES[$baseType]) && $name !== '' => "{$name}." . self::EXTERNAL_TYPES[$baseType],
                    default => null,
                },
            ];

            if (in_array($baseType, ['begin_group', 'begin_repeat'], true)) {
                $open[] = ['name' => $name, 'path' => $path, 'closes' => $baseType === 'begin_group' ? 'end_group' : 'end_repeat'];
            }
        }

        foreach ($open as $opener) {
            $problems[] = ['reason' => OwnerContentRefused::CONTENT_UNBALANCED, 'params' => ['position' => count($normalised)]];
        }

        $this->rows = $normalised;
        $this->structureProblems = $problems;
    }

    public static function fromParsed(ParsedModule $module): self
    {
        return new self(array_map(function (ParsedSurveyRow $row): ModuleRow {
            $texts = [];

            foreach ($row->texts as $text) {
                $texts[$text->field->value][$text->languageTag] = $text->text;
            }

            return new ModuleRow(
                name: $row->isClosing ? '' : $row->name,
                type: $row->type,
                columns: $row->columns,
                extra: array_column($row->extra, 'value', 'header'),
                texts: $texts,
            );
        }, $module->rows));
    }

    /** @return list<ModuleRow> */
    public function moduleRows(): array
    {
        return array_column($this->rows, 'row');
    }

    /** @return list<string> The names of the rows that are not closing rows. */
    public function names(): array
    {
        return array_values(array_map(fn (array $row): string => $row['name'], array_filter($this->rows, fn (array $row): bool => ! $row['isClosing'])));
    }

    /** @return list<string> */
    public function listNames(): array
    {
        return array_values(array_unique(array_filter(array_column($this->rows, 'listName'), fn (?string $name): bool => $name !== null)));
    }

    public function questionCount(): int
    {
        return count(array_filter($this->rows, fn (array $row): bool => ! $row['isClosing'] && ! in_array($row['baseType'], ['begin_group', 'begin_repeat'], true)));
    }

    /**
     * Every reason the content cannot be stored, found at once.
     *
     * @param  list<string>  $installedTags
     * @return list<array{reason: string, params: array<string, scalar>}>
     */
    public function problems(array $installedTags): array
    {
        $problems = $this->structureProblems;

        if ($this->questionCount() === 0) {
            $problems[] = ['reason' => OwnerContentRefused::REPLACEMENT_EMPTY, 'params' => []];
        }

        $seen = [];
        $fields = array_map(fn (TextField $field): string => $field->value, TextField::cases());

        foreach ($this->rows as $row) {
            if ($row['isClosing']) {
                continue;
            }

            if (preg_match(self::NAME_PATTERN, $row['name']) !== 1 || mb_strlen($row['name']) > 255) {
                $problems[] = ['reason' => OwnerContentRefused::QUESTION_NAME_INVALID, 'params' => ['name' => $row['name']]];
            } elseif (isset($seen[$row['name']])) {
                $problems[] = ['reason' => OwnerContentRefused::QUESTION_NAME_TAKEN, 'params' => ['name' => $row['name']]];
            }

            $seen[$row['name']] = true;

            if ($row['baseType'] === '') {
                $problems[] = ['reason' => OwnerContentRefused::QUESTION_TYPE_MISSING, 'params' => ['name' => $row['name']]];
            }

            foreach ($row['row']->texts as $field => $byTag) {
                if (! in_array($field, $fields, true)) {
                    $problems[] = ['reason' => OwnerContentRefused::TEXT_FIELD_UNKNOWN, 'params' => ['field' => (string) $field]];
                }

                foreach (array_keys($byTag) as $tag) {
                    if (! in_array($tag, $installedTags, true)) {
                        $problems[] = ['reason' => OwnerContentRefused::LANGUAGE_UNKNOWN, 'params' => ['language' => (string) $tag]];
                    }
                }
            }
        }

        return array_values(array_unique($problems, SORT_REGULAR));
    }

    /** SHA-256 of the canonical JSON of the rows, by the recipe of `ParsedModule::hash()`. */
    public function hash(): string
    {
        $hashable = [];

        foreach ($this->rows as $row) {
            $texts = [];

            foreach ($row['row']->texts as $field => $byTag) {
                foreach ($byTag as $tag => $text) {
                    $texts[] = [(string) $field, (string) $tag, (string) $text];
                }
            }

            sort($texts);

            $hashable[] = [
                $row['name'],
                $row['row']->type,
                $row['path'],
                $row['listName'],
                $row['attachmentName'],
                array_map(fn (string $column): ?string => $row['row']->columns[$column] ?? null, ParsedSurveyRow::COLUMNS),
                self::extraPairs($row['row']->extra),
                $texts,
            ];
        }

        return hash('sha256', json_encode($hashable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, string>  $extra
     * @return list<array{header: string, value: string}>
     */
    public static function extraPairs(array $extra): array
    {
        $pairs = [];

        foreach ($extra as $header => $value) {
            $pairs[] = ['header' => (string) $header, 'value' => (string) $value];
        }

        return $pairs;
    }
}

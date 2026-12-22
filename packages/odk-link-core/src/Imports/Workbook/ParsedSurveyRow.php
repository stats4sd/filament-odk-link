<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use Stats4sd\OdkLink\Core\Enums\TextField;

final readonly class ParsedSurveyRow
{
    public const string CLOSING_PREFIX = '__end:';

    /** The expression columns, in the fixed order the content hash uses. */
    public const array COLUMNS = ['relevant', 'constraint', 'calculation', 'required', 'read_only', 'default', 'repeat_count', 'appearance', 'parameters', 'choice_filter', 'trigger'];

    /**
     * @param  int  $sheetRow  Row number in the workbook, for messages.
     * @param  string  $name  The authored name, `__end:{opener}` for a closing row, `''` when the cell is blank.
     * @param  string  $type  As authored, trimmed. `''` when the cell is blank.
     * @param  string  $baseType  First word, normalised: `begin_group`, `select_one`, `select_one_from_file`, …
     * @param  int  $position  1-based within the module.
     * @param  string  $path  The enclosing groups and repeats: `''`, `/hh_group`, `/crop_rep/plot_rep`.
     * @param  array<string, ?string>  $columns  The eleven expression columns by column name.
     * @param  list<array{header: string, value: string}>  $extra
     * @param  list<ParsedText>  $texts
     */
    public function __construct(
        public int $sheetRow,
        public string $name,
        public string $type,
        public string $baseType,
        public bool $isClosing,
        public int $position,
        public string $path,
        public ?string $listName,
        public ?string $attachmentName,
        public array $columns,
        public array $extra,
        public array $texts,
    ) {}

    public function isOpener(): bool
    {
        return in_array($this->baseType, ['begin_group', 'begin_repeat'], true);
    }

    public function isStructure(): bool
    {
        return $this->isOpener() || $this->isClosing;
    }

    /** The words of the type after the first: a list or file name, `or_other`. */
    public function typeArguments(): array
    {
        $words = preg_split('/\s+/', $this->type, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = strtolower($words[0] ?? '');

        return array_slice($words, in_array($first, ['begin', 'end'], true) ? 2 : 1);
    }

    public function text(TextField $field, string $languageTag): ?string
    {
        foreach ($this->texts as $text) {
            if ($text->field === $field && $text->languageTag === $languageTag) {
                return $text->text;
            }
        }

        return null;
    }

    /**
     * The row as the content hash sees it.
     *
     * @return list<mixed>
     */
    public function hashable(): array
    {
        $texts = array_map(fn (ParsedText $text): array => [$text->field->value, $text->languageTag, $text->text], $this->texts);
        sort($texts);

        return [
            $this->name,
            $this->type,
            $this->path,
            $this->listName,
            $this->attachmentName,
            array_map(fn (string $column): ?string => $this->columns[$column] ?? null, self::COLUMNS),
            $this->extra,
            $texts,
        ];
    }
}

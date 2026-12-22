<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

use Stats4sd\OdkLink\Core\Enums\TextField;

/** One survey row of a form, in the form's order, with the text it shows in each of the form's languages. */
final readonly class ResolvedRow
{
    public const array LIST_TYPES = ['select_one', 'select_multiple', 'rank'];

    /** Row types that open or close structure, or only show text: they hold no answer. */
    public const array WITHOUT_ANSWER = ['begin_group', 'end_group', 'begin_repeat', 'end_repeat', 'note'];

    /** Types that show nothing to the respondent, so need no label. */
    public const array UNLABELLED_TYPES = [
        'calculate', 'hidden', 'start', 'end', 'today', 'deviceid', 'phonenumber', 'username', 'email', 'audit',
        'simserial', 'subscriberid', 'start-geopoint', 'background-audio', 'background-geopoint', 'csv-external', 'xml-external',
    ];

    /**
     * @param  string  $name  `__end:{opener}` for the row that closes a group or repeat.
     * @param  string  $type  As authored.
     * @param  string  $baseType  `begin_group`, `select_one`, `text`, …
     * @param  array<string, ?string>  $columns  The eleven expression columns by name.
     * @param  list<array{header: string, value: string}>  $extra
     * @param  ?int  $listId  The key of the row's list in `FormDefinition::$lists`; null when it has none or it cannot be resolved.
     * @param  array<string, array<string, ResolvedText>>  $texts  Field => language tag => text. A language with no text is absent.
     */
    public function __construct(
        public int $id,
        public int $moduleId,
        public string $moduleKey,
        public string $name,
        public string $type,
        public string $baseType,
        public bool $isClosing,
        public string $path,
        public array $columns,
        public array $extra,
        public ?int $listId,
        public ?string $attachmentName,
        public array $texts,
    ) {}

    /** @return array{0: string, 1: list<string>} The base type and the words after it. */
    public static function typeParts(string $type): array
    {
        $words = preg_split('/\s+/', $type, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = strtolower($words[0] ?? '');
        $second = strtolower($words[1] ?? '');

        if (in_array($first, ['begin', 'end'], true) && in_array($second, ['group', 'repeat'], true)) {
            return ["{$first}_{$second}", array_slice($words, 2)];
        }

        return [$first, array_slice($words, 1)];
    }

    public function isStructure(): bool
    {
        return $this->isClosing || in_array($this->baseType, ['begin_group', 'begin_repeat'], true);
    }

    public function isRepeat(): bool
    {
        return $this->baseType === 'begin_repeat';
    }

    /** A row a respondent or a calculation gives a value to. */
    public function holdsAnswer(): bool
    {
        return ! in_array($this->baseType, self::WITHOUT_ANSWER, true);
    }

    public function usesList(): bool
    {
        return in_array($this->baseType, self::LIST_TYPES, true);
    }

    public function takesLabel(): bool
    {
        return ! $this->isStructure() && ! in_array($this->baseType, self::UNLABELLED_TYPES, true);
    }

    public function text(TextField $field, string $tag): ?ResolvedText
    {
        return $this->texts[$field->value][$tag] ?? null;
    }
}

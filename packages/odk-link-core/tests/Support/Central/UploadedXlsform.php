<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * What the fake reads from an uploaded XLSForm: its identity, the fields Central would list and
 * the attachments it would expect.
 *
 * This stands in for pyxform, and only for well-formed workbooks. It does not validate: Central's
 * conversion errors and warnings are not reproduced.
 */
class UploadedXlsform
{
    private const FIELD_TYPES = [
        'integer' => 'int',
        'decimal' => 'decimal',
        'date' => 'date',
        'today' => 'date',
        'time' => 'time',
        'datetime' => 'dateTime',
        'start' => 'dateTime',
        'end' => 'dateTime',
        'geopoint' => 'geopoint',
        'geotrace' => 'geotrace',
        'geoshape' => 'geoshape',
        'image' => 'binary',
        'audio' => 'binary',
        'video' => 'binary',
        'file' => 'binary',
        'begin_group' => 'structure',
        'begin_repeat' => 'repeat',
    ];

    /**
     * @param  array<int, array{path: string, name: string, type: string, binary: ?bool, selectMultiple: ?bool}>  $fields
     * @param  array<string, string>  $attachments  file name => Central's attachment type (`file`, `image`, `audio`, `video`)
     */
    public function __construct(
        public ?string $formId,
        public string $version,
        public ?string $title,
        public array $fields,
        public array $attachments,
    ) {}

    public static function fromBytes(string $bytes): self
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fake-odk-central-');
        file_put_contents($path, $bytes);

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($path);
        } finally {
            unlink($path);
        }

        $settings = self::rows($workbook->getSheetByName('settings'))[0] ?? [];
        $survey = self::rows($workbook->getSheetByName('survey'));
        $choices = self::rows($workbook->getSheetByName('choices'));

        $workbook->disconnectWorksheets();

        return new self(
            formId: self::filled($settings['form_id'] ?? null),
            version: (string) ($settings['version'] ?? ''),
            title: self::filled($settings['form_title'] ?? null),
            fields: self::fields($survey),
            attachments: [...self::mediaAttachments($choices), ...self::mediaAttachments($survey), ...self::fileAttachments($survey)],
        );
    }

    /**
     * Rows keyed by the heading as typed, without blank rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function rows(?Worksheet $sheet): array
    {
        if ($sheet === null) {
            return [];
        }

        $table = $sheet->toArray(null, false, false, false);
        $headings = array_map(fn (mixed $heading) => trim((string) $heading), array_shift($table) ?? []);
        $rows = [];

        foreach ($table as $cells) {
            $row = [];

            foreach ($headings as $column => $heading) {
                if ($heading !== '') {
                    $row[$heading] = $cells[$column] ?? null;
                }
            }

            if (array_filter($row, fn (mixed $value) => self::filled($value) !== null) !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $survey
     * @return array<int, array{path: string, name: string, type: string, binary: ?bool, selectMultiple: ?bool}>
     */
    private static function fields(array $survey): array
    {
        $fields = [];
        $open = [];

        foreach ($survey as $row) {
            $type = self::typeOf($row);
            $name = self::filled($row['name'] ?? null);

            if (in_array($type, ['end_group', 'end_repeat'], true)) {
                array_pop($open);

                continue;
            }

            if ($type === '' || $name === null) {
                continue;
            }

            $fieldType = self::FIELD_TYPES[$type] ?? 'string';

            $fields[] = [
                'path' => '/' . implode('/', [...$open, $name]),
                'name' => $name,
                'type' => $fieldType,
                'binary' => $fieldType === 'binary' ? true : null,
                'selectMultiple' => str_starts_with($type, 'select_multiple') ? true : null,
            ];

            if (in_array($type, ['begin_group', 'begin_repeat'], true)) {
                $open[] = $name;
            }
        }

        return [
            ...$fields,
            ['path' => '/meta', 'name' => 'meta', 'type' => 'structure', 'binary' => null, 'selectMultiple' => null],
            ['path' => '/meta/instanceID', 'name' => 'instanceID', 'type' => 'string', 'binary' => null, 'selectMultiple' => null],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $survey
     * @return array<string, string>
     */
    private static function fileAttachments(array $survey): array
    {
        $attachments = [];

        foreach ($survey as $row) {
            $words = preg_split('/\s+/', trim((string) ($row['type'] ?? ''))) ?: [];
            $name = self::filled($row['name'] ?? null);

            match (true) {
                in_array($words[0], ['select_one_from_file', 'select_multiple_from_file'], true) && isset($words[1]) => $attachments[$words[1]] = 'file',
                $words[0] === 'csv-external' && $name !== null => $attachments["{$name}.csv"] = 'file',
                $words[0] === 'xml-external' && $name !== null => $attachments["{$name}.xml"] = 'file',
                default => null,
            };
        }

        return $attachments;
    }

    /**
     * Media columns of the survey or choices sheet: `image`, `media::image`, `media::audio::English (en)`, …
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private static function mediaAttachments(array $rows): array
    {
        $attachments = [];

        foreach ($rows as $row) {
            foreach ($row as $heading => $value) {
                $matched = preg_match('/^(?:media::)?(big-image|image|audio|video)(?:::.*)?$/i', (string) $heading, $found);
                $file = self::filled($value);

                if ($matched === 1 && $file !== null) {
                    $attachments[$file] = str_replace('big-image', 'image', strtolower($found[1]));
                }
            }
        }

        return $attachments;
    }

    /** @param  array<string, mixed>  $row */
    private static function typeOf(array $row): string
    {
        $type = strtolower(trim((string) ($row['type'] ?? '')));

        return (string) preg_replace('/^(begin|end)[ _](group|repeat)$/', '$1_$2', $type);
    }

    private static function filled(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}

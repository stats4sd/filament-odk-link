<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Builds a small `.xlsx` in a temporary file, for the workbook cases that are not worth a committed fixture.
 *
 * `small()` is the valid workbook the malformed fixtures are made from: module `people`, questions
 * `full_name`, `age` and `consent`, list `yn`, one language. A test replaces a sheet to break one thing:
 *
 *     WorkbookBuilder::small()->survey([['module' => 'people', 'type' => 'text', 'name' => 'q1']])->path();
 *
 * A row is `header => value`; the headers of a sheet are the keys of its rows in order of first appearance.
 * `sheet()` takes the cells as they are, first row the headers, for duplicate or blank headers. A value that
 * starts with `=` is written as a formula. The files are removed when the process ends.
 */
final class WorkbookBuilder
{
    public const string ENGLISH = 'English (en)';

    /** @var array<string, list<list<mixed>>> */
    private array $sheets = [];

    private ?string $macros = null;

    /** @var list<string> */
    private static array $written = [];

    public static function make(): self
    {
        return new self;
    }

    public static function small(): self
    {
        return self::make()
            ->survey([
                ['module' => 'people', 'type' => 'text', 'name' => 'full_name', 'label::English (en)' => 'Name', 'required' => 'yes'],
                ['module' => 'people', 'type' => 'integer', 'name' => 'age', 'label::English (en)' => 'Age'],
                ['module' => 'people', 'type' => 'select_one yn', 'name' => 'consent', 'label::English (en)' => 'Consent given?'],
            ])
            ->choices([
                ['list_name' => 'yn', 'name' => 1, 'label::English (en)' => 'Yes'],
                ['list_name' => 'yn', 'name' => 0, 'label::English (en)' => 'No'],
            ])
            ->settings(['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'version' => '1', 'default_language' => self::ENGLISH]);
    }

    /**
     * A realistic large workbook, for the performance test: `$questions` questions spread evenly over
     * `$modules` modules, each module inside a group of its own; `$repeats` repeats, the last one nested in
     * the one before it; a label in every language on every question, a hint on every third and a
     * constraint message on every tenth; every fifth question a select, so each of the `$lists` lists of
     * `$choicesPerList` choices is used; one cascading pair of lists; one CSV and one image attachment; a
     * `bind::` column.
     *
     * The same arguments give the same content. `$relabelQuestions` and `$relabelChoices` change the default
     * language label of that many questions and choices, spread over the workbook: a replacement.
     *
     * @param  array<string, string>  $languages  Tag => name. The first is the default language.
     */
    public static function large(
        int $questions = 400,
        array $languages = ['en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'pt' => 'Portuguese'],
        int $modules = 10,
        int $lists = 40,
        int $choicesPerList = 8,
        int $repeats = 4,
        int $relabelQuestions = 0,
        int $relabelChoices = 0,
    ): self {
        $headers = array_map(fn (string $tag, string $name): string => "{$name} ({$tag})", array_keys($languages), $languages);
        $texts = fn (string $field, string $text): array => array_combine(
            array_map(fn (string $header): string => "{$field}::{$header}", $headers),
            array_map(fn (string $header): string => "{$text} [{$header}]", $headers),
        );
        $perModule = intdiv($questions, $modules);
        $relabelEvery = $relabelQuestions > 0 ? max(1, intdiv($questions, $relabelQuestions)) : 0;
        $survey = [];
        $number = 0;
        $relabelled = 0;

        for ($module = 0; $module < $modules; $module++) {
            $key = "module_{$module}";
            $row = fn (array $cells): array => ['module' => $key, ...$cells];
            $survey[] = $row(['type' => 'begin_group', 'name' => "group_{$module}", ...$texts('label', "Section {$module}")]);

            // The first modules open a repeat after their fifth question; the last of them nests a second one.
            $opensRepeat = $module < $repeats - 1;
            $nestsRepeat = $repeats > 1 && $module === $repeats - 2;
            $open = [];

            for ($index = 0; $index < $perModule; $index++, $number++) {
                if ($index === 5 && $opensRepeat) {
                    $survey[] = $row(['type' => 'begin_repeat', 'name' => $open[] = "repeat_{$module}", ...$texts('label', "Repeat {$module}")]);
                }

                if ($index === 10 && $nestsRepeat) {
                    $survey[] = $row(['type' => 'begin_repeat', 'name' => $open[] = "repeat_{$module}_inner", ...$texts('label', "Inner repeat {$module}")]);
                }

                $name = "q_{$number}";
                $label = "Question {$number}";

                if ($relabelEvery > 0 && $relabelled < $relabelQuestions && $number % $relabelEvery === 0) {
                    $label .= ' (revised)';
                    $relabelled++;
                }

                $cells = ['name' => $name, ...$texts('label', $label)];

                $cells += match (true) {
                    $number === 1 => ['type' => 'select_one list_1', 'choice_filter' => 'parent=${q_0}'],
                    $number === 2 => ['type' => 'select_one_from_file places.csv'],
                    $number === 3 => ['type' => 'note', 'media::image::' . $headers[0] => 'logo.png'],
                    $number % 5 === 0 => ['type' => ($number % 10 === 0 ? 'select_one' : 'select_multiple') . ' list_' . (intdiv($number, 5) % $lists)],
                    $number % 5 === 4 => ['type' => 'integer', 'default' => 0],
                    $number % 5 === 3 => ['type' => 'decimal'],
                    default => ['type' => 'text', 'bind::odk:length' => 120],
                };

                if ($number % 3 === 0) {
                    $cells += $texts('hint', "Hint {$number}");
                }

                if ($number % 10 === 4) {
                    $cells += ['constraint' => '. >= 0', 'required' => 'yes', ...$texts('constraint_message', "Not below zero ({$number})")];
                }

                $survey[] = $row($cells);
            }

            foreach (array_reverse($open) as $ignored) {
                $survey[] = $row(['type' => 'end_repeat']);
            }

            $survey[] = $row(['type' => 'end_group']);
        }

        $relabelChoiceEvery = $relabelChoices > 0 ? max(1, intdiv($lists * $choicesPerList, $relabelChoices)) : 0;
        $choices = [];
        $relabelled = 0;

        for ($list = 0, $number = 0; $list < $lists; $list++) {
            for ($choice = 0; $choice < $choicesPerList; $choice++, $number++) {
                $label = "Choice {$list}.{$choice}";

                if ($relabelChoiceEvery > 0 && $relabelled < $relabelChoices && $number % $relabelChoiceEvery === 0) {
                    $label .= ' (revised)';
                    $relabelled++;
                }

                $choices[] = [
                    'list_name' => "list_{$list}",
                    'name' => "c_{$choice}",
                    ...$texts('label', $label),
                    // The second list cascades from the first: each of its choices belongs to one choice of that.
                    'parent' => $list === 1 ? 'c_' . ($choice % 2) : null,
                ];
            }
        }

        return self::make()
            ->survey($survey)
            ->choices($choices)
            ->settings(['form_title' => 'Large workbook', 'form_id' => 'large_workbook', 'version' => '1', 'default_language' => $headers[0], 'instance_name' => 'concat("Large ", ${q_5})']);
    }

    /** @param  list<array<string, mixed>>  $rows */
    public function survey(array $rows): self
    {
        return $this->sheet('survey', self::table($rows));
    }

    /** @param  list<array<string, mixed>>  $rows */
    public function choices(array $rows): self
    {
        return $this->sheet('choices', self::table($rows));
    }

    /** @param  array<string, mixed>  $values  Row 2 of the settings sheet. */
    public function settings(array $values): self
    {
        return $this->sheet('settings', self::table([$values]));
    }

    /** @param  list<list<mixed>>  $cells  Rows of cells, the first being the headers. */
    public function sheet(string $name, array $cells): self
    {
        $this->sheets[$name] = $cells;

        return $this;
    }

    public function withoutSheet(string $name): self
    {
        unset($this->sheets[$name]);

        return $this;
    }

    public function renameSheet(string $from, string $to): self
    {
        $sheets = [];

        foreach ($this->sheets as $name => $cells) {
            $sheets[$name === $from ? $to : $name] = $cells;
        }

        $this->sheets = $sheets;

        return $this;
    }

    /** Makes the file a macro-enabled workbook: it carries a VBA project part. */
    public function withMacros(string $bytes = 'not a real VBA project'): self
    {
        $this->macros = $bytes;

        return $this;
    }

    /** Writes the workbook and returns its path. */
    public function path(): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        foreach ($this->sheets as $name => $rows) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($name);

            foreach ($rows as $rowIndex => $row) {
                foreach (array_values($row) as $columnIndex => $value) {
                    if ($value !== null) {
                        $sheet->setCellValue([$columnIndex + 1, $rowIndex + 1], $value);
                    }
                }
            }
        }

        if ($this->macros !== null) {
            $spreadsheet->setMacrosCode($this->macros);
        }

        $path = self::temporaryPath();
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /** A new path for a file that is removed when the process ends. */
    public static function temporaryPath(string $extension = 'xlsx'): string
    {
        if (self::$written === []) {
            register_shutdown_function(function (): void {
                foreach (self::$written as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            });
        }

        return self::$written[] = sys_get_temp_dir() . '/odk-link-workbook-' . bin2hex(random_bytes(8)) . ".{$extension}";
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<mixed>>
     */
    private static function table(array $rows): array
    {
        $headers = [];

        foreach ($rows as $row) {
            foreach (array_keys($row) as $header) {
                $headers[$header] = true;
            }
        }

        $headers = array_map(strval(...), array_keys($headers));

        return [$headers, ...array_map(fn (array $row): array => array_map(fn (string $header): mixed => $row[$header] ?? null, $headers), $rows)];
    }
}

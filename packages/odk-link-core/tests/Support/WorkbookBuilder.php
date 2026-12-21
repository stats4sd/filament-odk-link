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

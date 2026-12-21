<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Changes a copy of an existing workbook, for the cases that are one edit away from a committed fixture:
 *
 *     WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'module', 12, 'crops')->save();
 *
 * The original file is never written. `save()` with no edit gives the same cells in different bytes (the
 * copy carries its own identifier), which is a re-saved workbook: a different checksum, the same content.
 * The copies are removed when the process ends.
 */
final class WorkbookEditor
{
    private function __construct(private Spreadsheet $workbook) {}

    public static function open(string $path): self
    {
        $reader = IOFactory::createReader(IOFactory::READER_XLSX);
        $reader->setReadDataOnly(true);

        return new self($reader->load($path));
    }

    /** Sets the cell of a data row (2 is the first) under the header as typed. Null empties it. */
    public function set(string $sheet, string $header, int $row, mixed $value): self
    {
        $this->sheet($sheet)->setCellValue([$this->column($sheet, $header), $row], $value);

        return $this;
    }

    /** Sets a cell by its coordinate, `A1` for the first header. */
    public function setCell(string $sheet, string $coordinate, mixed $value): self
    {
        $this->sheet($sheet)->setCellValue($coordinate, $value);

        return $this;
    }

    /** @param  array<string, mixed>  $row  `header => value`, under headers the sheet already has. */
    public function appendRow(string $sheet, array $row): self
    {
        $number = $this->sheet($sheet)->getHighestDataRow() + 1;

        foreach ($row as $header => $value) {
            $this->set($sheet, $header, $number, $value);
        }

        return $this;
    }

    public function removeRow(string $sheet, int $row): self
    {
        $this->sheet($sheet)->removeRow($row);

        return $this;
    }

    /** Adds a column at the end of the sheet; `$values` are its cells from row 2 down. */
    public function addColumn(string $sheet, string $header, array $values = []): self
    {
        $worksheet = $this->sheet($sheet);
        $column = count($this->headers($sheet)) + 1;
        $worksheet->setCellValue([$column, 1], $header);

        foreach (array_values($values) as $index => $value) {
            $worksheet->setCellValue([$column, $index + 2], $value);
        }

        return $this;
    }

    public function renameSheet(string $from, string $to): self
    {
        $this->sheet($from)->setTitle($to);

        return $this;
    }

    public function removeSheet(string $sheet): self
    {
        $this->workbook->removeSheetByIndex($this->workbook->getIndex($this->sheet($sheet)));

        return $this;
    }

    /** Writes the copy and returns its path. */
    public function save(): string
    {
        $this->workbook->getProperties()->setDescription('Copy ' . bin2hex(random_bytes(8)));

        $path = WorkbookBuilder::temporaryPath();
        (new Xlsx($this->workbook))->save($path);

        return $path;
    }

    private function sheet(string $name): Worksheet
    {
        return $this->workbook->getSheetByName($name) ?? throw new LogicException("The workbook has no sheet [{$name}].");
    }

    /** @return array<int, string>  Column index (A is 1) => header as typed. */
    private function headers(string $sheet): array
    {
        $headers = [];

        foreach ($this->sheet($sheet)->toArray(null, false, false, false)[0] ?? [] as $index => $header) {
            if ($header !== null && $header !== '') {
                $headers[$index + 1] = (string) $header;
            }
        }

        return $headers;
    }

    private function column(string $sheet, string $header): int
    {
        $column = array_search($header, $this->headers($sheet), true);

        return $column === false ? throw new LogicException("The sheet [{$sheet}] has no column [{$header}].") : $column;
    }
}

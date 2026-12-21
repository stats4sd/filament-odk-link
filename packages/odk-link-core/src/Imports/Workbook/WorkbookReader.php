<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads an `.xlsx` workbook into plain values, with PhpSpreadsheet's Xlsx reader and nothing of Laravel
 * Excel: headers stay as typed, zero stays zero and no formula is calculated.
 *
 * The file is untrusted. It is opened only when it starts as a zip, no part of it may expand beyond
 * MAX_MEMBER_BYTES, the row limit is checked from a streamed count before any cell is loaded, and only
 * values are read: no style, drawing, macro or external link.
 */
final class WorkbookReader
{
    /** The sheets that are read. `entities` is recognised and reported, not read. */
    public const array SHEETS = ['survey', 'choices', 'settings'];

    public const int DEFAULT_MAX_ROWS = 20000;

    /**
     * The most one part of the zip (a sheet, the shared strings) may expand to. Set here so the limit does
     * not follow the host's `memory_limit`, which is what PhpSpreadsheet derives it from.
     */
    public const int MAX_MEMBER_BYTES = 16 * 1024 * 1024;

    private const string ZIP_SIGNATURE = "PK\x03\x04";

    public function __construct(
        private int $maxRows = self::DEFAULT_MAX_ROWS,
        private int $maxMemberBytes = self::MAX_MEMBER_BYTES,
    ) {}

    /** Never throws for a bad file: an unreadable one is a RawWorkbook with a `file_unreadable` issue. */
    public function read(string $path): RawWorkbook
    {
        try {
            return $this->readWorkbook($path);
        } catch (Throwable) {
            return self::unreadable();
        }
    }

    private function readWorkbook(string $path): RawWorkbook
    {
        // An encrypted workbook and an old `.xls` are OLE files, not zips: neither is ever handed on.
        if (! is_file($path) || file_get_contents($path, false, null, 0, 4) !== self::ZIP_SIGNATURE) {
            return self::unreadable();
        }

        $reader = $this->reader();

        if (! $reader->canRead($path)) {
            return self::unreadable();
        }

        $lastRows = [];

        foreach ($reader->listWorksheetInfo($path) as $sheet) {
            $lastRows[$sheet['worksheetName']] = $sheet['totalRows'];
        }

        $sheetNames = array_map(strval(...), array_keys($lastRows));
        $issues = $this->sheetIssues($sheetNames, $lastRows);

        if (array_any($issues, fn (WorkbookIssue $issue): bool => $issue->isError())) {
            return new RawWorkbook($sheetNames, [], $issues);
        }

        $reader->setLoadSheetsOnly(array_values(array_intersect(self::SHEETS, $sheetNames)));
        $workbook = $reader->load($path);

        try {
            $sheets = [];

            foreach (self::SHEETS as $name) {
                $worksheet = $workbook->getSheetByName($name);

                if ($worksheet !== null) {
                    $sheets[$name] = $this->sheet($name, $worksheet);
                }
            }
        } finally {
            $workbook->disconnectWorksheets();
        }

        if ($sheets['survey']->headers === [] || $sheets['survey']->rows === []) {
            $issues[] = IssueCode::SheetEmpty->issue('survey', params: ['sheet' => 'survey']);
        }

        return new RawWorkbook($sheetNames, $sheets, $issues);
    }

    private function reader(): Xlsx
    {
        /** @var Xlsx $reader Never IOFactory::load(), which guesses the type from the content. */
        $reader = IOFactory::createReader(IOFactory::READER_XLSX);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setMaxLength($this->maxMemberBytes);

        return $reader;
    }

    /**
     * What the sheet list alone says: no `survey` sheet, an `entities` sheet, too many rows.
     *
     * @param  list<string>  $sheetNames
     * @param  array<array-key, int>  $lastRows  The last row that holds a value, by sheet name.
     * @return list<WorkbookIssue>
     */
    private function sheetIssues(array $sheetNames, array $lastRows): array
    {
        $issues = [];

        if (! in_array('survey', $sheetNames, true)) {
            $issues[] = IssueCode::SheetMissing->issue('survey', params: ['sheet' => 'survey', 'found' => self::nearMiss('survey', $sheetNames)]);
        }

        if (in_array('entities', $sheetNames, true)) {
            $issues[] = IssueCode::SheetIgnored->issue('entities', params: ['sheet' => 'entities']);
        }

        $dataRows = ['survey' => max(0, ($lastRows['survey'] ?? 0) - 1), 'choices' => max(0, ($lastRows['choices'] ?? 0) - 1)];

        if (array_sum($dataRows) > $this->maxRows) {
            $largest = $dataRows['choices'] > $dataRows['survey'] ? 'choices' : 'survey';

            $issues[] = IssueCode::TooManyRows->issue($largest, params: ['sheet' => $largest, 'limit' => $this->maxRows]);
        }

        return $issues;
    }

    /**
     * A sheet whose name differs from the wanted one only by case or spaces.
     *
     * @param  list<string>  $sheetNames
     */
    private static function nearMiss(string $wanted, array $sheetNames): ?string
    {
        return array_find(
            $sheetNames,
            fn (string $name): bool => mb_strtolower((string) preg_replace('/[\s\x{00A0}]+/u', '', $name)) === $wanted,
        );
    }

    private function sheet(string $name, Worksheet $worksheet): RawSheet
    {
        $headers = [];
        $rows = [];

        foreach ($worksheet->getRowIterator() as $row) {
            $cells = [];
            $formulas = [];
            $cellIterator = $row->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(true);

            foreach ($cellIterator as $cell) {
                // The stored value: never getCalculatedValue() or getFormattedValue().
                $value = CellValue::normalise($cell->getValue());

                if ($value === null) {
                    continue;
                }

                $column = Coordinate::columnIndexFromString($cell->getColumn());
                $cells[$column] = $value;

                if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                    $formulas[] = $column;
                }
            }

            if ($cells === []) {
                continue;
            }

            ksort($cells);

            if ($row->getRowIndex() > 1) {
                $rows[] = new RawRow($row->getRowIndex(), $cells, $formulas);

                continue;
            }

            foreach ($cells as $column => $value) {
                $headers[] = new RawHeader($column, Coordinate::stringFromColumnIndex($column), $value, mb_strtolower($value));
            }
        }

        return new RawSheet($name, $headers, $rows);
    }

    private static function unreadable(): RawWorkbook
    {
        return new RawWorkbook(issues: [IssueCode::FileUnreadable->issue()]);
    }
}

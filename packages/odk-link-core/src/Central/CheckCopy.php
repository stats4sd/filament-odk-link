<?php

namespace Stats4sd\OdkLink\Core\Central;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use RuntimeException;

/**
 * The copy of a workbook that is sent to ODK Central to be checked. Its settings sheet names the template's
 * check form and the version `check`; the survey and choices sheets are the workbook's own. The stored
 * revision is never altered.
 */
final class CheckCopy
{
    public const string Version = 'check';

    private const string SettingsSheet = 'settings';

    /**
     * Writes the copy to a temporary file, which the caller removes.
     *
     * @throws RuntimeException when the copy cannot be written
     */
    public static function make(string $workbookPath, string $formId): string
    {
        $workbook = (new XlsxReader)->load($workbookPath);

        try {
            $settings = self::settingsSheet($workbook);
            self::set($settings, 'form_id', $formId);
            self::set($settings, 'version', self::Version);

            $path = tempnam(sys_get_temp_dir(), 'odk-link-check-');

            if ($path === false) {
                throw new RuntimeException('No temporary file could be made for the workbook check.');
            }

            // Formulas are written as they are: nothing in an uploaded workbook is calculated here.
            (new XlsxWriter($workbook))->setPreCalculateFormulas(false)->save($path);

            return $path;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private static function settingsSheet(Spreadsheet $workbook): Worksheet
    {
        foreach ($workbook->getAllSheets() as $sheet) {
            if (mb_strtolower(trim($sheet->getTitle())) === self::SettingsSheet) {
                return $sheet;
            }
        }

        $sheet = $workbook->createSheet();
        $sheet->setTitle(self::SettingsSheet);

        return $sheet;
    }

    /** Sets the value under the heading, in the first row of values. The heading is added when the sheet lacks it. */
    private static function set(Worksheet $sheet, string $heading, string $value): void
    {
        $lastColumn = 0;
        $column = null;

        foreach ($sheet->getRowIterator(1, 1) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $title = trim((string) $cell->getValue());

                if ($title === '') {
                    continue;
                }

                $lastColumn = max($lastColumn, Coordinate::columnIndexFromString($cell->getColumn()));

                if (mb_strtolower($title) === $heading) {
                    $column ??= $cell->getColumn();
                }
            }
        }

        if ($column === null) {
            $column = Coordinate::stringFromColumnIndex($lastColumn + 1);
            $sheet->setCellValueExplicit("{$column}1", $heading, DataType::TYPE_STRING);
        }

        $sheet->setCellValueExplicit("{$column}2", $value, DataType::TYPE_STRING);
    }
}

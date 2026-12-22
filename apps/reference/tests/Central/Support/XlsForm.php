<?php

namespace Tests\Central\Support;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Small synthetic XLSForm workbooks for the real-Central suite, written to temporary files that are removed
 * when the process ends. Each has one module and one or two questions: enough for ODK Central to convert.
 */
class XlsForm
{
    /** A form of one text question, `respondent`, as the sandbox publishes it. */
    public static function small(string $formId, string $version = '1', ?string $title = null): string
    {
        return self::write(
            [['module' => 'people', 'type' => 'text', 'name' => 'respondent', 'label::English (en)' => 'Respondent']],
            ['form_title' => $title ?? "Synthetic form {$formId}", 'form_id' => $formId, 'version' => $version],
        );
    }

    /** A question with no label in any language: ODK Central cannot convert it. */
    public static function withUnlabelledQuestion(): string
    {
        return self::write(
            [
                ['module' => 'people', 'type' => 'text', 'name' => 'respondent', 'label::English (en)' => 'Respondent'],
                ['module' => 'people', 'type' => 'select_one yn', 'name' => 'consent', 'label::English (en)' => ''],
            ],
            ['form_title' => 'Synthetic form with an unlabelled question', 'form_id' => 'synthetic_unlabelled', 'version' => '1'],
            [['list_name' => 'yn', 'name' => '1', 'label::English (en)' => 'Yes'], ['list_name' => 'yn', 'name' => '0', 'label::English (en)' => 'No']],
        );
    }

    /** A language column without a language code: ODK Central converts it and warns. */
    public static function withWarning(): string
    {
        return self::write(
            [['module' => 'people', 'type' => 'text', 'name' => 'respondent', 'label::Synthetic' => 'Respondent']],
            ['form_title' => 'Synthetic form with a warning', 'form_id' => 'synthetic_warning', 'version' => '1'],
        );
    }

    /**
     * @param  list<array<string, string>>  $survey
     * @param  array<string, string>  $settings
     * @param  list<array<string, string>>  $choices
     */
    public static function write(array $survey, array $settings, array $choices = []): string
    {
        $workbook = new Spreadsheet;
        $workbook->removeSheetByIndex(0);

        foreach (['survey' => $survey, 'choices' => $choices, 'settings' => [$settings]] as $title => $rows) {
            $sheet = $workbook->createSheet();
            $sheet->setTitle($title);
            $headers = array_keys(array_merge(...($rows === [] ? [['list_name' => '', 'name' => '']] : $rows)));
            $sheet->fromArray([$headers, ...array_map(
                fn (array $row): array => array_map(fn (string $header): string => $row[$header] ?? '', $headers),
                $rows,
            )], null, 'A1', true);
        }

        $path = tempnam(sys_get_temp_dir(), 'odk-link-e2e-');

        if ($path === false) {
            throw new RuntimeException('No temporary file could be made for a workbook.');
        }

        (new Xlsx($workbook))->save($path);
        $workbook->disconnectWorksheets();
        register_shutdown_function(fn () => @unlink($path));

        return $path;
    }
}

<?php

/** @noinspection ALL */

/** @noinspection PhpStanGlobal */

namespace Stats4sd\OdkLink\Core\Services;

use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class HelperService
{
    public static function getOdkVariablesToIgnore(): array
    {
        return [
            '__id',
            'instanceID',
            'meta',
            'deviceid',
            'start_time',
            'end_time',
            '_id',
            'uuid',
            '__version__',
            '_xform_id_string',
            '_uuid',
            '_attachments',
            '_status',
            '_geolocation',
            '_submission_time',
            '_tags',
            '_notes',
            '_validation_status',
            '_submitted_by',
        ];
    }

    /** @return Collection<int, covariant Collection<string, covariant string|null>>
     * @throws FileNotFoundException
     */
    public static function importCsvFileToCollection(string $filePath): Collection
    {
        // Read CSV file content, call trim() to remove last blank line
        $csvFileContent = trim(File::get($filePath));

        // remove newlines within cells
        $csvFileContent = preg_replace('/\"(.+)\n\"/', '$1', $csvFileContent);

        // remove \u{FEFF} within cells
        $csvFileContent = str_replace("\u{FEFF}", '', $csvFileContent);

        // Split by new line. Use the PHP_EOL constant for cross-platform compatibility.
        $lines = explode(PHP_EOL, $csvFileContent);

        $header = str_getcsv(array_shift($lines));
        $rows = [];

        foreach ($lines as $line) {
            $rows[] = new Collection(array_combine($header, str_getcsv($line)));
        }

        return new Collection($rows);
    }
}

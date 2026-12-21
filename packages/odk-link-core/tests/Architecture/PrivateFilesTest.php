<?php

/*
 * P30 / L84: the package never generates a URL to a stored file. A file is reached through
 * Actions\DownloadFile, which asks the access gate first.
 */

it('never asks the media library or a disk for a URL in shipping code', function () {
    $root = dirname(__DIR__, 2);
    $forbidden = ['getUrl', 'getFullUrl', 'getTemporaryUrl', 'getTemporaryUploadUrl', 'getAvailableUrl', 'getAvailableFullUrl', 'getFirstMediaUrl', 'getFirstTemporaryUrl', 'getSrcset', 'temporaryUrl', 'temporaryUploadUrl'];
    $calls = [];

    foreach (['src', 'database', 'config', 'routes', 'resources'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && $token[0] === T_STRING && in_array($token[1], $forbidden, true)) {
                    $calls[] = substr($file->getPathname(), strlen($root) + 1) . ": {$token[1]}";
                }
            }
        }
    }

    expect($calls)->toBe([]);
});

it('ships the download controller as the only HTTP entry point', function () {
    $controllers = glob(dirname(__DIR__, 2) . '/src/Http/Controllers/*.php');

    expect(array_map(basename(...), $controllers))->toBe(['DownloadFileController.php'])
        ->and(file_get_contents(dirname(__DIR__, 2) . '/routes/odk-link.php'))->toContain("Route::get('files/{uuid}', DownloadFileController::class)");
});

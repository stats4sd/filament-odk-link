<?php

use Illuminate\Support\Facades\Route;
use Stats4sd\OdkLink\Core\Http\Controllers\DownloadFileController;

/*
 * Loaded by the provider inside a group that applies `odk-link.routes.prefix` and
 * `odk-link.routes.middleware`, and only when `odk-link.routes.enabled` is true.
 */
Route::get('files/{uuid}', DownloadFileController::class)
    ->whereUuid('uuid')
    ->name('odk-link.files.download');

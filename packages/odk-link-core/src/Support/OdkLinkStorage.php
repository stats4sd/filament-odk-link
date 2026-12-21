<?php

namespace Stats4sd\OdkLink\Core\Support;

/**
 * The one disk every package file is stored on.
 *
 * Every media collection names it, so the media library's default disk (`public` unless the host changed it)
 * is never used for a workbook or a submission file.
 */
final class OdkLinkStorage
{
    public static function disk(): string
    {
        return config('odk-link.storage.disk') ?: 'local';
    }
}

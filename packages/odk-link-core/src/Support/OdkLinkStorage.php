<?php

namespace Stats4sd\OdkLink\Core\Support;

use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;

/**
 * The one disk every package file is stored on: `odk-link.storage.disk`.
 *
 * Every media collection names it, so the media library's default disk (`public` unless the host changed it)
 * is never used for a workbook or a submission file. There is no fallback: a missing or publicly readable
 * disk is refused here too, because console processes are not validated at boot.
 */
final class OdkLinkStorage
{
    /** @throws MissingPrecondition */
    public static function disk(): string
    {
        foreach (HostConfiguration::storageProblems() as $problem) {
            throw MissingPrecondition::because($problem);
        }

        return config('odk-link.storage.disk');
    }
}

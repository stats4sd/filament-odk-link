<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

/**
 * The version string a build has on ODK Central: `{YmdHis in UTC}.{build number}`, for example
 * `20261222101502.7`. The number makes it unique within the form; the time keeps it unique on ODK Central
 * when a form is deleted and made again under the same id, because ODK Central never publishes a version it
 * has already seen. It is decided when the build is recorded, before any request, and is in no hash.
 */
class BuildVersion
{
    public function next(int $number): string
    {
        return now()->utc()->format('YmdHis') . '.' . $number;
    }
}

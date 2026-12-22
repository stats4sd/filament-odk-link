<?php

namespace Stats4sd\OdkLink\Core\Central;

enum WorkbookCheckStatus: string
{
    /** Accepted, possibly with warnings. */
    case Passed = 'passed';

    /** ODK Central returned conversion errors. */
    case Rejected = 'rejected';

    /** A timeout, a server error or an authentication failure. */
    case Unavailable = 'unavailable';

    /** No ODK Central URL or credentials, or no real checker is bound. */
    case NotConfigured = 'not_configured';

    /** True when ODK Central gave an answer about the workbook. */
    public function answered(): bool
    {
        return $this === self::Passed || $this === self::Rejected;
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Enums;

/** Where an uploaded workbook stands. Derived from the revision, its template and its operation; never stored. */
enum RevisionState: string
{
    /** Its content is what the template holds. */
    case Current = 'current';

    /** Imported earlier and since replaced. */
    case Imported = 'imported';

    /** Its import is queued or running. */
    case Pending = 'pending';

    /** Its import failed. The file is kept so it can be downloaded. */
    case Failed = 'failed';

    /** No import was ever started for it: the request died between storing the file and starting the run. */
    case Abandoned = 'abandoned';
}

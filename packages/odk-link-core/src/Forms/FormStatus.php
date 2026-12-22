<?php

namespace Stats4sd\OdkLink\Core\Forms;

/** The one word a list shows for a form. */
enum FormStatus: string
{
    case Closed = 'closed';
    case NeverDeployed = 'never_deployed';
    case DraftOutOfDate = 'draft_out_of_date';
    case Published = 'published';

    /** A current draft that is not, or not yet, what is live. */
    case DraftReady = 'draft_ready';
}

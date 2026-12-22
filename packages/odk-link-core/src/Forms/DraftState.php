<?php

namespace Stats4sd\OdkLink\Core\Forms;

/** Where a form's draft on ODK Central stands, from the platform's own records. */
enum DraftState: string
{
    /** No draft has been deployed. */
    case None = 'none';

    /** The draft is what the form is now, as far as anything recorded says. */
    case Current = 'current';

    /** Something the form is built from has changed since the draft was built. */
    case OutOfDate = 'out_of_date';
}

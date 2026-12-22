<?php

namespace Stats4sd\OdkLink\Core\Forms;

/** Where the published form stands against the draft. */
enum LiveState: string
{
    case NotPublished = 'not_published';

    /** What is live is the current draft. */
    case Current = 'current';

    /** There is a newer draft than what is live, or the form has changed since. */
    case Behind = 'behind';
}

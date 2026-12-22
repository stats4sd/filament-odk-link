<?php

namespace Stats4sd\OdkLink\Core\Support;

enum SubmissionOutcome: string
{
    case New = 'new';
    case Revised = 'revised';
    case Removed = 'removed';
}

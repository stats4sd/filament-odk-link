<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Forms\FormValidation;
use Stats4sd\OdkLink\Core\Models\FormBuild;

/** What `FormBuilder::snapshot()` recorded: the build of the form as it is now, new or found again. */
final readonly class BuildSnapshot
{
    /**
     * @param  bool  $reused  An existing build has the same hashes: nothing was inserted.
     * @param  array{since: string, reason: string}|null  $consumedStale  The mark taken from the form, to be put back if the run fails.
     * @param  list<array{code: string, params: array<string, scalar|list<scalar>>}>  $warnings  The validation's warnings, for the operation. `instance_name_dropped` names the missing questions.
     */
    public function __construct(
        public FormBuild $build,
        public bool $reused,
        public BuildInputs $inputs,
        public FormValidation $validation,
        public ?array $consumedStale,
        public array $warnings = [],
    ) {}
}

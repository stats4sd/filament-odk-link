<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A form's build is live on ODK Central, its app users have access and a draft of it is there again.
 * Dispatched once per published build, after the commit of the run that completed all three: a run that
 * only confirms an already published build dispatches nothing. Never dispatched by a deploy.
 */
final readonly class FormPublished implements ShouldDispatchAfterCommit
{
    /**
     * @param  ?int  $previousBuildId  The build that was live before this run, when it was another one.
     * @param  bool  $draftRefreshed  This run had to send the build to ODK Central as a draft before publishing it.
     */
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $buildId,
        public string $centralVersion,
        public ?int $previousBuildId,
        public int $operationId,
        public ?int $requestedBy,
        public bool $draftRefreshed,
    ) {}
}

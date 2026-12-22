<?php

namespace Stats4sd\OdkLink\Core\Central;

/** What one reconciliation of a form's app-user assignments did on ODK Central. The ids are ODK Central's actor ids. */
final readonly class FormAccessResult
{
    /**
     * @param  bool  $published  False when the form has no published build: nothing was asked of ODK Central.
     * @param  list<int>  $assigned  Assignments made by this call.
     * @param  list<int>  $unassigned  Assignments removed by this call.
     * @param  list<int>  $unknown  Assigned actors the platform does not know. They are left as they are.
     */
    public function __construct(
        public bool $published,
        public array $assigned = [],
        public array $unassigned = [],
        public array $unknown = [],
    ) {}

    public static function notPublished(): self
    {
        return new self(false);
    }

    /** True when this call wrote to ODK Central. */
    public function changed(): bool
    {
        return $this->assigned !== [] || $this->unassigned !== [];
    }
}

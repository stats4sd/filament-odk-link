<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

/** A template item and an owner's item of the same name, side by side. Nothing merges them. */
final readonly class OwnerCollision
{
    public const string CHOICE = 'choice';

    public const string CHOICE_LIST = 'choice_list';

    public const string QUESTION = 'question';

    public const string MODULE = 'module';

    /**
     * @param  string  $kind  `choice`, `choice_list`, `question` or `module`.
     * @param  int  $templateItemId  The id of the template's own row.
     * @param  string  $in  The list of a choice, the module of a question, else the template's title.
     * @param  list<int>  $ownerIds
     */
    public function __construct(
        public string $kind,
        public int $templateItemId,
        public string $name,
        public string $in,
        public array $ownerIds,
    ) {}
}

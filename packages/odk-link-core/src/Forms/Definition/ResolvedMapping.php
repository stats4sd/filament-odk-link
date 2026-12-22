<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

/** The data table the answers at one path of the form go to: the root (`''`) or one repeat. */
final readonly class ResolvedMapping
{
    public const string TEMPLATE = 'template';

    public const string OWNER = 'owner';

    /**
     * @param  ?int  $dataTableId  Null when nothing maps the path yet: the build gives an owner's own repeat a table.
     * @param  ?int  $tableOwnerId  Null for a shared table.
     * @param  ?string  $origin  `owner` for the owner's mapping, `template` for the template's, null for none.
     * @param  bool  $ownerRepeat  The repeat is the owner's own: it is in an owner's module or replacement.
     * @param  list<ResolvedVariable>  $variables  One per question of the form that holds an answer at this path, in form order.
     */
    public function __construct(
        public string $path,
        public ?int $dataTableId,
        public ?string $dataTableName,
        public ?int $tableOwnerId,
        public ?string $origin,
        public bool $ownerRepeat,
        public array $variables,
    ) {}
}

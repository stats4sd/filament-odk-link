<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

/** Where one question's answers land in its data table. */
final readonly class ResolvedVariable
{
    /**
     * @param  string  $type  The question's base type.
     * @param  ?int  $variableId  Null when the table has no variable of that name yet: the build creates it.
     * @param  ?string  $existingType  The type of the variable that exists.
     * @param  bool  $shared  The question is the template's, so its variable is shared; false for an owner's question.
     */
    public function __construct(
        public string $name,
        public string $type,
        public ?int $variableId,
        public ?string $existingType,
        public bool $shared,
        public ?int $listId,
    ) {}

    public function conflicts(): bool
    {
        return $this->existingType !== null && $this->existingType !== $this->type;
    }
}

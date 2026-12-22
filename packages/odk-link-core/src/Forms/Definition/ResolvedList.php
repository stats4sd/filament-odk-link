<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

/**
 * One choice list as one owner's form has it: the template's choices in template order without the ones the
 * owner hides, then the owner's own in the owner's order. Wherever the form uses the list, this is it.
 */
final readonly class ResolvedList
{
    /**
     * @param  bool  $ownedByOwner  The owner made the list for its own questions.
     * @param  bool  $retired  The list has left the template and is kept for what still uses it.
     * @param  list<string>  $extraFields  Headers of the choices' other columns, in order.
     * @param  list<ResolvedChoice>  $choices
     * @param  list<array{id: int, name: string, filterKey: string}>  $hidden  The template choices the owner leaves out.
     */
    public function __construct(
        public int $id,
        public string $listName,
        public bool $ownedByOwner,
        public bool $retired,
        public array $extraFields,
        public array $choices,
        public array $hidden,
    ) {}
}

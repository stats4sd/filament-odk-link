<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;

/** Everything validation found in one resolved form, with the definition it was found in. */
final readonly class FormValidation
{
    /** @param  list<DefinitionProblem>  $problems */
    public function __construct(
        public FormDefinition $definition,
        public array $problems,
    ) {}

    /** @return list<DefinitionProblem> What stops a build. */
    public function blocking(): array
    {
        return array_values(array_filter($this->problems, fn (DefinitionProblem $problem): bool => $problem->isBlocking()));
    }

    /** @return list<DefinitionProblem> */
    public function warnings(): array
    {
        return array_values(array_filter($this->problems, fn (DefinitionProblem $problem): bool => ! $problem->isBlocking()));
    }

    public function passes(): bool
    {
        return $this->blocking() === [];
    }

    /** @return list<DefinitionProblem> */
    public function of(ProblemCode $code): array
    {
        return array_values(array_filter($this->problems, fn (DefinitionProblem $problem): bool => $problem->code === $code));
    }

    /** @return list<string> The codes found, each once. */
    public function codes(): array
    {
        return array_values(array_unique(array_map(fn (DefinitionProblem $problem): string => $problem->code->value, $this->problems)));
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Forms;

/**
 * One thing validation found in a resolved form. The parameters may hold text a user typed: escape the
 * message when it is shown as HTML.
 */
final readonly class DefinitionProblem
{
    /** @param  array<string, scalar|list<scalar>>  $params */
    public function __construct(
        public ProblemCode $code,
        public array $params = [],
    ) {}

    public function isBlocking(): bool
    {
        return $this->code->isBlocking();
    }

    public function message(): string
    {
        $params = array_map(fn (mixed $value): string => is_array($value) ? implode(', ', $value) : (string) $value, $this->params);

        $key = "odk-link::forms.problems.{$this->code->value}";

        if (isset($this->params['count']) && is_int($this->params['count'])) {
            return trans_choice($key, $this->params['count'], $params);
        }

        return (string) __($key, $params);
    }

    /** @return array{code: string, blocking: bool, params: array<string, scalar|list<scalar>>} */
    public function toArray(): array
    {
        return ['code' => $this->code->value, 'blocking' => $this->isBlocking(), 'params' => $this->params];
    }
}

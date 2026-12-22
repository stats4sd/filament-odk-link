<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;
use Stats4sd\OdkLink\Core\Imports\Template\OwnerCollisions;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Every local problem of a resolved form, found at once and before anything is sent to ODK Central.
 *
 * A blocking problem is one a build must refuse on; a warning is for a person to read. Its one query is the
 * collisions between the template's items and this owner's, which are a fact of the stored rows and not of
 * the resolved form.
 */
class FormValidator
{
    public function validate(FormDefinition $definition): FormValidation
    {
        $problems = [
            ...$this->structure($definition),
            ...$this->collisions($definition),
            ...$this->labels($definition),
            ...$this->lists($definition),
            ...$this->references($definition),
            ...$this->attachments($definition),
            ...$this->mappings($definition),
            ...$this->warnings($definition),
        ];

        return new FormValidation($definition, $problems);
    }

    /** @return list<DefinitionProblem> */
    private function structure(FormDefinition $definition): array
    {
        $problems = [];

        if (array_filter($definition->rows, fn (ResolvedRow $row): bool => ! $row->isStructure()) === []) {
            $problems[] = ProblemCode::FormEmpty->problem();
        }

        $modulesOf = [];

        foreach ($definition->questions() as $row) {
            $modulesOf[$row->name][] = $row->moduleKey;
        }

        foreach ($modulesOf as $name => $modules) {
            if (count($modules) > 1) {
                $problems[] = ProblemCode::DuplicateQuestionName->problem(['name' => (string) $name, 'modules' => array_values(array_unique($modules))]);
            }
        }

        return $problems;
    }

    /** @return list<DefinitionProblem> */
    private function collisions(FormDefinition $definition): array
    {
        $template = Template::query()->find($definition->templateId);

        if ($template === null) {
            return [];
        }

        $problems = [];

        foreach (OwnerCollisions::of($template, $definition->ownerId) as $collision) {
            $problems[] = ProblemCode::OwnerCollision->problem(['kind' => $collision->kind, 'name' => $collision->name, 'in' => $collision->in]);
        }

        return $problems;
    }

    /**
     * A choice, and a row of a type that shows a label, needs one in every language of the form. A row with
     * no label in any language and a hint in this one is let through, as the import lets it through.
     *
     * @return list<DefinitionProblem>
     */
    private function labels(FormDefinition $definition): array
    {
        $tags = $definition->languageTags();
        $problems = [];

        foreach ($definition->rows as $row) {
            if (! $row->takesLabel()) {
                continue;
            }

            $missing = self::missingIn($row->texts[TextField::Label->value] ?? [], $tags);

            if (count($missing) === count($tags)) {
                $missing = array_values(array_filter($missing, fn (string $tag): bool => self::isBlank($row->text(TextField::Hint, $tag))));
            }

            if ($missing !== []) {
                $problems[] = ProblemCode::LabelMissing->problem(['item' => $row->name, 'module' => $row->moduleKey, 'languages' => $missing]);
            }
        }

        foreach ($definition->lists as $list) {
            foreach ($list->choices as $choice) {
                $missing = self::missingIn($choice->texts[TextField::Label->value] ?? [], $tags);

                if ($missing !== []) {
                    $problems[] = ProblemCode::LabelMissing->problem(['item' => "{$list->listName}/{$choice->name}", 'list' => $list->listName, 'languages' => $missing]);
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, ResolvedText>  $texts
     * @param  list<string>  $tags
     * @return list<string>
     */
    private static function missingIn(array $texts, array $tags): array
    {
        return array_values(array_filter($tags, fn (string $tag): bool => self::isBlank($texts[$tag] ?? null)));
    }

    private static function isBlank(?ResolvedText $text): bool
    {
        return $text === null || $text->isBlank();
    }

    /** @return list<DefinitionProblem> */
    private function lists(FormDefinition $definition): array
    {
        $problems = [];
        $reported = [];

        foreach ($definition->rows as $row) {
            if (! $row->usesList()) {
                continue;
            }

            if ($row->listId === null) {
                $problems[] = ProblemCode::ChoiceListMissing->problem(['question' => $row->name, 'list' => ResolvedRow::typeParts($row->type)[1][0] ?? '']);

                continue;
            }

            $list = $definition->lists[$row->listId];

            if ($list->choices === [] && ! isset($reported[$list->id])) {
                $reported[$list->id] = true;
                $problems[] = ProblemCode::ChoiceListEmpty->problem(['list' => $list->listName]);
            }
        }

        return $problems;
    }

    /** @return list<DefinitionProblem> */
    private function references(FormDefinition $definition): array
    {
        $known = array_fill_keys($definition->questionNames(), true);
        $problems = [];

        foreach ($definition->rows as $row) {
            $referred = [];

            foreach ($row->columns as $expression) {
                $referred = [...$referred, ...References::in($expression)];
            }

            foreach ($row->texts as $byLanguage) {
                foreach ($byLanguage as $text) {
                    $referred = [...$referred, ...References::in($text->text)];
                }
            }

            $unknown = array_values(array_unique(array_filter($referred, fn (string $name): bool => ! isset($known[$name]))));

            if ($unknown !== []) {
                $problems[] = ProblemCode::UnknownReference->problem(['question' => $row->name, 'module' => $row->moduleKey, 'names' => $unknown]);
            }
        }

        return $problems;
    }

    /** @return list<DefinitionProblem> */
    private function attachments(FormDefinition $definition): array
    {
        $problems = [];

        foreach ($definition->attachments as $attachment) {
            if ($attachment->source === AttachmentSource::EntityList || $attachment->available) {
                continue;
            }

            $problems[] = ProblemCode::AttachmentMissing->problem(['name' => $attachment->name, 'questions' => $attachment->referencedBy]);
        }

        return $problems;
    }

    /** @return list<DefinitionProblem> */
    private function mappings(FormDefinition $definition): array
    {
        $problems = [];

        foreach ($definition->mappings as $mapping) {
            if ($mapping->dataTableId === null) {
                // The owner's own repeat gets its table at build; the template's structure must have one.
                if (! $mapping->ownerRepeat) {
                    $problems[] = ProblemCode::MappingMissing->problem(['path' => $mapping->path]);
                }

                continue;
            }

            if ($mapping->tableOwnerId !== null && $mapping->tableOwnerId !== $definition->ownerId) {
                $problems[] = ProblemCode::MappingTableNotPermitted->problem(['path' => $mapping->path]);

                continue;
            }

            foreach ($mapping->variables as $variable) {
                if ($variable->conflicts()) {
                    $problems[] = ProblemCode::VariableTypeConflict->problem([
                        'name' => $variable->name,
                        'table' => (string) $mapping->dataTableName,
                        'existing' => (string) $variable->existingType,
                        'incoming' => $variable->type,
                    ]);
                }
            }
        }

        return $problems;
    }

    /** @return list<DefinitionProblem> */
    private function warnings(FormDefinition $definition): array
    {
        $problems = [];

        if (! $definition->defaultLanguageAvailable) {
            $problems[] = ProblemCode::DefaultLanguageUnavailable->problem(['used' => (string) $definition->defaultLanguage?->tag]);
        }

        if ($definition->instanceNameDropped) {
            $problems[] = ProblemCode::InstanceNameDropped->problem();
        }

        $staleIn = [];

        foreach ($definition->modules as $module) {
            if ($module->baseChanged) {
                $problems[] = ProblemCode::ReplacementBaseChanged->problem(['module' => $module->key]);
            }

            $rows = $definition->rowsOf($module->key);

            if ($rows === []) {
                $problems[] = ProblemCode::ModuleEmpty->problem(['module' => $module->key]);
            }

            foreach ($rows as $row) {
                $staleIn["module:{$module->key}"] = ($staleIn["module:{$module->key}"] ?? 0) + self::staleCount($row->texts);
            }
        }

        foreach ($definition->lists as $list) {
            if ($list->retired) {
                $problems[] = ProblemCode::UsesRetiredList->problem(['list' => $list->listName]);
            }

            $staleIn["list:{$list->listName}"] = array_sum(array_map(fn (ResolvedChoice $choice): int => self::staleCount($choice->texts), $list->choices));
        }

        foreach (array_filter($staleIn) as $where => $count) {
            [$kind, $name] = explode(':', $where, 2);
            $problems[] = ProblemCode::TextStale->problem(['in' => $kind, 'name' => $name, 'count' => $count]);
        }

        return $problems;
    }

    /** @param  array<string, array<string, ResolvedText>>  $texts */
    private static function staleCount(array $texts): int
    {
        $count = 0;

        foreach ($texts as $byLanguage) {
            $count += count(array_filter($byLanguage, fn (ResolvedText $text): bool => $text->stale));
        }

        return $count;
    }
}

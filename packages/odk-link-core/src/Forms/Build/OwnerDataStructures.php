<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use LogicException;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedMapping;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedVariable;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Makes the data structures a form's own additions need, when it is built: a table and a mapping for an
 * owner's own repeat, a variable for each question that has none, and a retired variable brought back for a
 * question that has returned.
 *
 * It writes only what the resolved form describes as missing. A path of the template with no table, a table
 * of another owner and a variable of another type are for the validator to refuse: nothing is made for them.
 * Nothing is ever removed or retired here, because historical records still use a variable whose question
 * has gone. It marks no form: nothing a workbook is built from changes.
 *
 * Every insert ignores a row that is already there and is read again by the next resolution, so two forms
 * that build at once converge on one shared variable.
 */
class OwnerDataStructures
{
    private const int MAX_NAME_LENGTH = 255;

    private const int MAX_LABEL_LENGTH = 500;

    private Connection $database;

    private string $now;

    /** @return bool Whether anything was written: the caller then resolves the form again. */
    public function ensure(Form $form, FormDefinition $definition): bool
    {
        $this->database = $form->getConnection();
        $this->now = now()->format('Y-m-d H:i:s');

        $wrote = false;
        $root = $definition->mappings[''] ?? null;

        foreach ($definition->mappings as $mapping) {
            $tableId = $mapping->dataTableId;

            if ($tableId === null) {
                if (! $mapping->ownerRepeat || $root?->dataTableName === null) {
                    continue;
                }

                $tableId = $this->tableForOwnerRepeat($definition, $mapping, $root->dataTableName);
                $wrote = true;
            } elseif ($mapping->tableOwnerId !== null && $mapping->tableOwnerId !== $definition->ownerId) {
                continue;
            }

            $wrote = $this->reviveVariables($mapping) || $wrote;
            $wrote = $this->createVariables($definition, $mapping, $tableId) || $wrote;
        }

        return $wrote;
    }

    /**
     * The definition with the id of every variable the transaction's own reads cannot see.
     *
     * Two forms that build at once both try to make a shared variable. The second insert waits for the
     * first to commit and is then ignored, but a plain read in the second transaction still shows no such
     * row: its view of the database is older than the commit. A locking read shows it, so the variables
     * of each path that still lacks one are read here with a shared lock.
     */
    public function withCommittedVariables(Form $form, FormDefinition $definition): FormDefinition
    {
        $tableIds = [];

        foreach ($definition->mappings as $mapping) {
            if ($mapping->dataTableId !== null && array_any($mapping->variables, fn (ResolvedVariable $variable): bool => $variable->variableId === null)) {
                $tableIds[] = $mapping->dataTableId;
            }
        }

        if ($tableIds === []) {
            return $definition;
        }

        $stored = [];

        $variables = $form->getConnection()->table('odk_variables')
            ->whereIn('data_table_id', $tableIds)
            ->where(fn (Builder $query) => $query->whereNull('owner_id')->orWhere('owner_id', $definition->ownerId))
            ->orderBy('owner_key')
            ->sharedLock()
            ->get(['id', 'data_table_id', 'name', 'type']);

        foreach ($variables as $variable) {
            $stored[(int) $variable->data_table_id][(string) $variable->name] = $variable;
        }

        $mappings = array_map(fn (ResolvedMapping $mapping): ResolvedMapping => new ResolvedMapping(
            path: $mapping->path,
            dataTableId: $mapping->dataTableId,
            dataTableName: $mapping->dataTableName,
            tableOwnerId: $mapping->tableOwnerId,
            origin: $mapping->origin,
            ownerRepeat: $mapping->ownerRepeat,
            variables: array_map(function (ResolvedVariable $variable) use ($mapping, $stored): ResolvedVariable {
                $found = $variable->variableId === null ? ($stored[(int) $mapping->dataTableId][$variable->name] ?? null) : null;

                return $found === null ? $variable : new ResolvedVariable(
                    name: $variable->name,
                    type: $variable->type,
                    variableId: (int) $found->id,
                    existingType: (string) $found->type,
                    shared: $variable->shared,
                    listId: $variable->listId,
                );
            }, $mapping->variables),
        ), $definition->mappings);

        return new FormDefinition(...[...get_object_vars($definition), 'mappings' => $mappings]);
    }

    /** The owner's table for its own repeat, with the owner's mapping of the path to it. */
    private function tableForOwnerRepeat(FormDefinition $definition, ResolvedMapping $mapping, string $rootName): int
    {
        $repeatName = substr($mapping->path, (int) strrpos($mapping->path, '/') + 1);
        $base = mb_substr("{$rootName}_{$repeatName}", 0, self::MAX_NAME_LENGTH - 8);
        $label = $definition->defaultLanguage === null
            ? null
            : $definition->row($repeatName)?->text(TextField::Label, $definition->defaultLanguage->tag)?->text;

        // A name another build took between the read and the insert is not adopted: a table is never shared
        // because two names happen to match. The next free name is tried.
        $attempts = 0;

        do {
            if (++$attempts > 5) {
                throw new LogicException("No data table could be made for the repeat [{$repeatName}].");
            }

            $name = $this->freeName($base, $definition->ownerId);

            $inserted = $this->database->table('odk_data_tables')->insertOrIgnore([
                'owner_id' => $definition->ownerId,
                'name' => $name,
                'label' => mb_substr($label === null || trim($label) === '' ? $repeatName : $label, 0, self::MAX_NAME_LENGTH),
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ]);
        } while ($inserted === 0);

        $tableId = (int) $this->database->table('odk_data_tables')->where('owner_key', $definition->ownerId)->where('name', $name)->value('id');

        $this->database->table('odk_data_mappings')->insertOrIgnore([
            'template_id' => $definition->templateId,
            'owner_id' => $definition->ownerId,
            'path' => $mapping->path,
            'data_table_id' => $tableId,
            'is_override' => false,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        return $tableId;
    }

    /** The name, or the name with the first numeric suffix no table of the owner has. */
    private function freeName(string $name, int $ownerId): string
    {
        $taken = array_fill_keys(
            $this->database->table('odk_data_tables')
                ->where('owner_key', $ownerId)
                ->whereLike('name', addcslashes($name, '%_\\') . '%')
                ->pluck('name')
                ->all(),
            true,
        );

        $candidate = $name;

        for ($suffix = 2; isset($taken[$candidate]); $suffix++) {
            $candidate = "{$name}_{$suffix}";
        }

        return $candidate;
    }

    /** A retired variable of the same name and type is the question's variable again. It is never duplicated. */
    private function reviveVariables(ResolvedMapping $mapping): bool
    {
        $ids = [];

        foreach ($mapping->variables as $variable) {
            if ($variable->variableId !== null && ! $variable->conflicts()) {
                $ids[] = $variable->variableId;
            }
        }

        if ($ids === []) {
            return false;
        }

        return $this->database->table('odk_variables')
            ->whereIn('id', $ids)
            ->whereNotNull('retired_at')
            ->update(['retired_at' => null, 'updated_at' => $this->now]) > 0;
    }

    /**
     * A variable for each question of the path that has none: the owner's for its own question, a shared
     * one for a question of the template (a table the template was pointed at does not have them yet).
     */
    private function createVariables(FormDefinition $definition, ResolvedMapping $mapping, int $tableId): bool
    {
        $missing = array_values(array_filter($mapping->variables, fn (ResolvedVariable $variable): bool => $variable->variableId === null));

        if ($missing === []) {
            return false;
        }

        $position = (int) $this->database->table('odk_variables')->where('data_table_id', $tableId)->max('position');
        $defaultTag = $definition->defaultLanguage?->tag;
        $rows = [];

        foreach ($missing as $variable) {
            $label = $defaultTag === null ? null : $definition->row($variable->name)?->text(TextField::Label, $defaultTag)?->text;

            $rows[] = [
                'data_table_id' => $tableId,
                'owner_id' => $variable->shared ? null : $definition->ownerId,
                'name' => $variable->name,
                'label' => $label === null ? null : mb_substr($label, 0, self::MAX_LABEL_LENGTH),
                'type' => $variable->type,
                'position' => ++$position,
                'choice_list_id' => $variable->listId,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ];
        }

        $inserted = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            $inserted += $this->database->table('odk_variables')->insertOrIgnore($chunk);
        }

        return $inserted > 0;
    }
}

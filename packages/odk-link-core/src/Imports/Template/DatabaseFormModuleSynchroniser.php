<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * The synchroniser the package binds. It only ever adds: a selection row for each current template module a
 * form lacks, placed immediately after that module's template predecessor.
 *
 * A row that exists is never removed, never re-included and never moved relative to another existing row, so
 * a module an owner left out stays out and the owner's order stands. A retired module's row is left as it is.
 *
 * The forms, their owners, the template's modules and every selection are read in one query each, the result
 * is worked out in memory, and it is written with one bulk insert and one update per 500 rows: the number of
 * queries does not grow with the number of forms.
 */
class DatabaseFormModuleSynchroniser implements FormModuleSynchroniser
{
    private const int READ_CHUNK = 10000;

    private const int WRITE_CHUNK = 500;

    public function __construct(private ConfiguredModels $models) {}

    /**
     * @throws LogicException outside a transaction
     * @throws InvalidArgumentException for a form of another template
     */
    public function sync(Template $template, ?iterable $forms = null): FormSyncResult
    {
        $database = $template->getConnection();

        if ($database->transactionLevel() === 0) {
            throw new LogicException('Forms are brought in line with their template inside a database transaction that holds the template lock.');
        }

        $ownerOfForm = $this->ownersOfForms($template, $forms, $database);
        $activeOwners = $this->activeOwners(array_values(array_unique($ownerOfForm)));

        $active = [];
        $skipped = [];

        foreach ($ownerOfForm as $formId => $ownerId) {
            if (isset($activeOwners[$ownerId])) {
                $active[] = $formId;
            } else {
                $skipped[] = $formId;
            }
        }

        if ($active === []) {
            return new FormSyncResult([], $skipped);
        }

        $moduleIsOptional = $this->currentModules($template, $database);
        $selections = $this->selections($active, $database);

        $inserts = [];
        $moves = [];
        $gained = [];
        $now = now();

        foreach ($active as $formId) {
            $order = $this->withMissingModules($selections[$formId] ?? [], array_keys($moduleIsOptional));

            if (! array_any($order, fn (array $selection): bool => $selection['id'] === null)) {
                continue;
            }

            $gained[] = $formId;

            // Only a form that gained a row is renumbered, 1 to n in its existing order.
            foreach ($order as $index => $selection) {
                $position = $index + 1;

                if ($selection['id'] === null) {
                    $inserts[] = [
                        'form_id' => $formId,
                        'module_id' => $selection['module_id'],
                        'included' => ! $moduleIsOptional[$selection['module_id']],
                        'position' => $position,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ($selection['position'] !== $position) {
                    $moves[$selection['id']] = $position;
                }
            }
        }

        $this->move($moves, $database);

        foreach (array_chunk($inserts, self::WRITE_CHUNK) as $chunk) {
            $database->table('odk_form_modules')->insert($chunk);
        }

        return new FormSyncResult($active, $skipped, count($inserts), $gained);
    }

    /**
     * @param  iterable<Form>|null  $forms
     * @return array<int, int> Form id => owner id, in form id order.
     */
    private function ownersOfForms(Template $template, ?iterable $forms, Connection $database): array
    {
        if ($forms === null) {
            return $database->table('odk_forms')
                ->where('template_id', $template->getKey())
                ->orderBy('id')
                ->pluck('owner_id', 'id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        $owners = [];

        foreach ($forms as $form) {
            if ((int) $form->template_id !== (int) $template->getKey()) {
                throw new InvalidArgumentException('A form can only be brought in line with its own template.');
            }

            $owners[(int) $form->getKey()] = (int) $form->owner_id;
        }

        ksort($owners);

        return $owners;
    }

    /**
     * The owners that exist and are active. One query: an owner the host has deleted or soft-deleted is not
     * returned, and so is skipped like an inactive one.
     *
     * @param  list<int>  $ownerIds
     * @return array<int, true>
     */
    private function activeOwners(array $ownerIds): array
    {
        $ownerClass = $this->models->formOwnerClass();
        $active = [];

        foreach (array_chunk($ownerIds, self::READ_CHUNK) as $chunk) {
            foreach ($ownerClass::query()->whereKey($chunk)->get() as $owner) {
                if ($owner->isActiveOwner()) {
                    $active[(int) $owner->getKey()] = true;
                }
            }
        }

        return $active;
    }

    /** @return array<int, bool> The template's own modules that are not retired, in template order: id => optional. */
    private function currentModules(Template $template, Connection $database): array
    {
        return $database->table('odk_modules')
            ->where('template_id', $template->getKey())
            ->whereNull('owner_id')
            ->whereNull('retired_at')
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('is_optional', 'id')
            ->map(fn (mixed $optional): bool => (bool) $optional)
            ->all();
    }

    /**
     * @param  list<int>  $formIds
     * @return array<int, list<array{id: int, module_id: int, position: int}>> Form id => its selections, in its order.
     */
    private function selections(array $formIds, Connection $database): array
    {
        $selections = [];

        foreach (array_chunk($formIds, self::READ_CHUNK) as $chunk) {
            $rows = $database->table('odk_form_modules')
                ->whereIn('form_id', $chunk)
                ->orderBy('form_id')
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'form_id', 'module_id', 'position']);

            foreach ($rows as $row) {
                $selections[(int) $row->form_id][] = ['id' => (int) $row->id, 'module_id' => (int) $row->module_id, 'position' => (int) $row->position];
            }
        }

        return $selections;
    }

    /**
     * The form's selections in order, with a new entry (`id` null) for each template module it lacks.
     *
     * A missing module goes immediately after its predecessor: the nearest earlier template module the form
     * has, one added in this pass included. Whatever sat after the predecessor, an owner's own module too, is
     * then after the new module. With no predecessor it goes first.
     *
     * @param  list<array{id: int, module_id: int, position: int}>  $selections
     * @param  list<int>  $templateModuleIds  In template order.
     * @return list<array{id: ?int, module_id: int, position: ?int}>
     */
    private function withMissingModules(array $selections, array $templateModuleIds): array
    {
        $order = $selections;
        $present = array_column($selections, 'module_id');
        $predecessor = null;

        foreach ($templateModuleIds as $moduleId) {
            if (! in_array($moduleId, $present, true)) {
                $after = $predecessor === null ? -1 : (int) array_search($predecessor, array_column($order, 'module_id'), true);

                array_splice($order, $after + 1, 0, [['id' => null, 'module_id' => $moduleId, 'position' => null]]);
            }

            $predecessor = $moduleId;
        }

        return $order;
    }

    /** @param  array<int, int>  $moves  Selection id => new position. */
    private function move(array $moves, Connection $database): void
    {
        $now = now();

        foreach (array_chunk($moves, self::WRITE_CHUNK, preserve_keys: true) as $chunk) {
            // Ids and positions are integers of this class's own making, so they are written into the statement.
            $cases = '';

            foreach ($chunk as $id => $position) {
                $cases .= sprintf(' when %d then %d', $id, $position);
            }

            $database->table('odk_form_modules')
                ->whereIn('id', array_keys($chunk))
                ->update(['position' => $database->raw("case id{$cases} end"), 'updated_at' => $now]);
        }
    }
}

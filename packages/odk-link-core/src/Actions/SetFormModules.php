<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Sets which modules a form includes, and their order: the template's and the owner's own, in one list.
 *
 * The list is the whole form. It names every module the form has a selection for, once, in the order
 * wanted; a module that has left the template (retired) is not named and keeps its place after the module
 * it followed. A mandatory template module cannot be left out.
 *
 * It adds no selection: a new template module arrives through the import or `SyncFormWithTemplate`, an
 * owner's own through `CreateOwnerModule`. The selection the form already has writes nothing and marks
 * nothing.
 */
class SetFormModules
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
    ) {}

    /**
     * @param  list<array{module: int, included: bool}>  $selections
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerContentRefused `selection_incomplete`, `selection_unknown_module` or `module_mandatory`; nothing is changed
     */
    public function handle(Actor $by, Form $form, array $selections): Form
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_SELECTION, function (OwnerChange $change) use ($selections): Form {
            $stored = $change->database()->table('odk_form_modules as fm')
                ->join('odk_modules as m', 'm.id', '=', 'fm.module_id')
                ->where('fm.form_id', $change->form->getKey())
                ->orderBy('fm.position')
                ->orderBy('fm.id')
                ->get(['fm.id', 'fm.module_id', 'fm.included', 'fm.position', 'm.owner_id', 'm.is_optional', 'm.retired_at', 'm.label']);

            $wanted = $this->wanted($selections, $stored->all());
            $now = now();

            foreach ($stored as $row) {
                [$position, $included] = $wanted[(int) $row->module_id];

                if ((int) $row->position === $position && (bool) $row->included === $included) {
                    continue;
                }

                $change->database()->table('odk_form_modules')->where('id', $row->id)->update(['position' => $position, 'included' => $included, 'updated_at' => $now]);
                $change->made();
            }

            return $change->form;
        });
    }

    /**
     * @param  list<array{module: int, included: bool}>  $selections
     * @param  list<object>  $stored  The form's selections in their current order.
     * @return array<int, array{0: int, 1: bool}> Module id => its position and whether it is included.
     *
     * @throws OwnerContentRefused
     */
    private function wanted(array $selections, array $stored): array
    {
        $live = [];
        $retiredAfter = [];
        $previousLive = 0;

        foreach ($stored as $row) {
            if ($row->retired_at !== null) {
                $retiredAfter[$previousLive][] = $row;

                continue;
            }

            $live[(int) $row->module_id] = $row;
            $previousLive = (int) $row->module_id;
        }

        $named = [];

        foreach ($selections as $selection) {
            $moduleId = (int) $selection['module'];
            $row = $live[$moduleId] ?? throw OwnerContentRefused::because(OwnerContentRefused::SELECTION_UNKNOWN_MODULE);

            if (isset($named[$moduleId])) {
                throw OwnerContentRefused::because(OwnerContentRefused::SELECTION_INCOMPLETE);
            }

            if (! $selection['included'] && $row->owner_id === null && ! $row->is_optional) {
                throw OwnerContentRefused::because(OwnerContentRefused::MODULE_MANDATORY, ['module' => (string) $row->label]);
            }

            $named[$moduleId] = (bool) $selection['included'];
        }

        if (count($named) !== count($live)) {
            throw OwnerContentRefused::because(OwnerContentRefused::SELECTION_INCOMPLETE);
        }

        $wanted = [];
        $position = 0;
        $place = function (int $after) use (&$wanted, &$position, $retiredAfter): void {
            foreach ($retiredAfter[$after] ?? [] as $retired) {
                $wanted[(int) $retired->module_id] = [++$position, (bool) $retired->included];
            }
        };

        $place(0);

        foreach ($named as $moduleId => $included) {
            $wanted[$moduleId] = [++$position, $included];
            $place($moduleId);
        }

        return $wanted;
    }
}

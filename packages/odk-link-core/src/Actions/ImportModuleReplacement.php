<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Events\ModuleReplacementChanged;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidModuleWorkbook;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerLists;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookParser;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookValidator;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Replaces a module of an owner's form with the content of an uploaded workbook, checked by the rules of a
 * template workbook. The rows used are those of the workbook's module with the target's key, or of its
 * only module.
 *
 * A choice list the workbook brings that the template does not have becomes the owner's own list. For a
 * list the template has, the template's choices stand and the workbook's are ignored.
 */
class ImportModuleReplacement
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
        private OwnerLists $lists,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws InvalidWorkbookUpload missing, not .xlsx, empty or too large; nothing was read
     * @throws InvalidModuleWorkbook the workbook has errors; nothing was changed
     * @throws OwnerMismatch the module is not part of this form's template
     * @throws OwnerContentRefused `module_not_replaceable`, `module_not_in_workbook`, or every fault of the content
     */
    public function handle(Actor $by, Form $form, Module $module, WorkbookUpload $file, ManagedBy $managedBy = ManagedBy::Host): ModuleVariant
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        $file->assertAcceptable(InspectTemplateWorkbook::maxFileKilobytes());

        $workbook = (new WorkbookParser)->parse(
            (new WorkbookReader(InspectTemplateWorkbook::maxRows()))->read($file->path),
            Language::query()->pluck('tag')->all(),
        );

        $issues = (new IssueBag)->merge($workbook->issues)->merge((new WorkbookValidator)->validate($workbook));

        if ($issues->hasErrors()) {
            throw new InvalidModuleWorkbook($issues->all());
        }

        $modules = array_values(array_filter($workbook->modules, fn (ParsedModule $parsed): bool => $parsed->key !== ''));
        $parsed = $workbook->module((string) $module->key) ?? (count($modules) === 1 ? $modules[0] : null);

        if ($parsed === null) {
            throw OwnerContentRefused::because(OwnerContentRefused::MODULE_NOT_IN_WORKBOOK, ['module' => (string) $module->key]);
        }

        $moduleContent = ModuleContent::fromParsed($parsed);

        return $this->content->change($form, MarkFormsStale::MODULE_REPLACEMENT, function (OwnerChange $change) use ($module, $moduleContent, $workbook, $managedBy): ModuleVariant {
            $module = $this->modules->replaceable($change, $module);

            foreach ($moduleContent->listNames() as $listName) {
                $list = $workbook->choiceList($listName);

                if ($list !== null && $this->lists->createFromWorkbook($change, $list)) {
                    $change->made();
                }
            }

            $outcome = $this->modules->replace($change, $module, $moduleContent, $managedBy);

            if ($outcome !== OwnerModules::UNCHANGED) {
                event(new ModuleReplacementChanged((int) $change->form->getKey(), (int) $module->getKey(), $change->ownerId(), $outcome));
            }

            return $this->modules->writtenVariant($change, $module);
        });
    }
}

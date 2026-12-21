<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedAttachmentReference;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoiceList;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedRepeat;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookLanguage;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookParser;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookValidator;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Says what an import would find in a workbook, without importing it.
 *
 * Local checks only: no call to ODK Central and no write. The one query is the list of installed
 * languages (the gate adds the owner lookup of a private template).
 */
class InspectTemplateWorkbook
{
    public const int DEFAULT_MAX_FILE_KILOBYTES = 10240;

    public function __construct(private AccessGate $gate) {}

    /**
     * With a template, the gate is asked about that template; without one, about the named owner's scope
     * or the platform's.
     *
     * @throws AccessDenied|OwnerMismatch|OwnerInactive
     * @throws MissingPrecondition no language is installed
     * @throws InvalidWorkbookUpload missing, not .xlsx, empty or too large; nothing was read
     */
    public function handle(Actor $by, WorkbookUpload $file, ?Template $template = null, (Model & FormOwner) | null $owner = null): WorkbookInspection
    {
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template, $owner);

        $installedTags = Language::query()->pluck('tag')->all();

        if ($installedTags === []) {
            throw MissingPrecondition::because(HostEnvironment::noLanguages());
        }

        $file->assertAcceptable(self::maxFileKilobytes());

        $workbook = (new WorkbookParser)->parse((new WorkbookReader(self::maxRows()))->read($file->path), $installedTags);
        $issues = (new IssueBag)->merge($workbook->issues)->merge((new WorkbookValidator)->validate($workbook));

        return new WorkbookInspection(
            importable: ! $issues->hasErrors(),
            issues: $issues->all(),
            checksum: $file->checksum(),
            summary: self::summary($workbook),
        );
    }

    /** A host's published config may predate the `import` block, so each key has its default here. */
    public static function maxFileKilobytes(): int
    {
        return max(1, (int) config('odk-link.import.max_file_kilobytes', self::DEFAULT_MAX_FILE_KILOBYTES));
    }

    public static function maxRows(): int
    {
        return max(1, (int) config('odk-link.import.max_rows', WorkbookReader::DEFAULT_MAX_ROWS));
    }

    /** @return array{modules: list<string>, languages: list<string>, questions: int, choice_lists: int, choices: int, repeats: list<string>, attachments: list<string>, default_language: ?string} */
    private static function summary(ParsedWorkbook $workbook): array
    {
        $modules = array_values(array_filter($workbook->modules, fn (ParsedModule $module): bool => $module->key !== ''));
        $lists = array_values(array_filter($workbook->choiceLists, fn (ParsedChoiceList $list): bool => $list->listName !== ''));

        return [
            'modules' => array_map(fn (ParsedModule $module): string => $module->key, $modules),
            'languages' => array_map(fn (WorkbookLanguage $language): string => $language->tag, $workbook->languages),
            'questions' => count(array_filter($workbook->surveyRows(), fn (array $row): bool => self::isQuestion($row[1]))),
            'choice_lists' => count($lists),
            'choices' => array_sum(array_map(fn (ParsedChoiceList $list): int => count($list->choices), $lists)),
            'repeats' => array_map(fn (ParsedRepeat $repeat): string => $repeat->path, $workbook->repeats),
            'attachments' => array_map(fn (ParsedAttachmentReference $attachment): string => $attachment->name, $workbook->attachments),
            'default_language' => $workbook->settings->defaultLanguageTag,
        ];
    }

    private static function isQuestion(ParsedSurveyRow $row): bool
    {
        return ! $row->isStructure();
    }
}

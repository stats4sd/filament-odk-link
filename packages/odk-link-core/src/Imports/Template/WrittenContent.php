<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;

/**
 * What the writer matched and wrote, by id. The sweep, the data structures and the report work from it:
 * a base row that is not in a `matched` set here is absent from the workbook.
 */
final class WrittenContent
{
    /** @var array<string, int> List name => id, for every list of the workbook. */
    public array $listIds = [];

    /** @var array<string, int> Module key => id, for every module of the workbook. */
    public array $moduleIds = [];

    /** @var array<string, int> Module key => id of its template variant. */
    public array $variantIds = [];

    /** @var array<string, int> Row name => id, for every row of the workbook. */
    public array $rowIds = [];

    /** @var array<int, true> */
    public array $matchedListIds = [];

    /** @var array<int, true> */
    public array $matchedChoiceIds = [];

    /** @var array<int, true> */
    public array $matchedRowIds = [];

    /** @var array<int, true> */
    public array $matchedModuleIds = [];

    /** @var array<string, array<int, true>> Collision kind => ids of the template items this run created or brought back. */
    public array $introduced = [];

    /** @var array<string, list<ParsedSurveyRow>> Module key => the rows this run created in it. */
    public array $addedRows = [];

    /** @var array<string, list<ParsedChoice>> List name => the choices this run created in it. */
    public array $addedChoices = [];

    /** @var array<string, true> The attachment names the workbook refers to. */
    public array $referencedAttachments = [];

    /** The template's default language after this import, used to read a label. */
    public ?string $defaultLanguageTag = null;

    public ?int $defaultLanguageId = null;

    public function introduce(string $kind, int $id): void
    {
        $this->introduced[$kind][$id] = true;
    }
}

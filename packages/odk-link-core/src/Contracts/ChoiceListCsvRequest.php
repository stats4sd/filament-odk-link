<?php

namespace Stats4sd\OdkLink\Core\Contracts;

use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedLanguage;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedList;

/** What a `ChoiceListCsvProvider` is asked for: one attachment of one form, and the list it is made from. */
final readonly class ChoiceListCsvRequest
{
    /**
     * @param  ResolvedList  $list  As the form has it: without the owner's hidden choices, with the owner's own.
     * @param  list<ResolvedLanguage>  $languages  The form's languages, in order.
     */
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $templateId,
        public string $attachmentName,
        public ResolvedList $list,
        public array $languages,
        public ?ResolvedLanguage $defaultLanguage,
    ) {}
}

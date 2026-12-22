<?php

namespace Stats4sd\OdkLink\Core\Forms;

/** What validation of a resolved form can report. A blocking problem stops a build; a warning does not. */
enum ProblemCode: string
{
    case FormEmpty = 'form_empty';
    case DuplicateQuestionName = 'duplicate_question_name';
    case OwnerCollision = 'owner_collision';
    case LabelMissing = 'label_missing';
    case ChoiceListMissing = 'choice_list_missing';
    case ChoiceListEmpty = 'choice_list_empty';
    case UnknownReference = 'unknown_reference';
    case AttachmentMissing = 'attachment_missing';
    case MappingMissing = 'mapping_missing';
    case MappingTableNotPermitted = 'mapping_table_not_permitted';
    case VariableTypeConflict = 'variable_type_conflict';

    /** Found when the attachments of a build are collected (C6), not by the validator. */
    case AttachmentSourceUnavailable = 'attachment_source_unavailable';
    case ChoiceListCsvInvalid = 'choice_list_csv_invalid';

    case ReplacementBaseChanged = 'replacement_base_changed';
    case TextStale = 'text_stale';
    case DefaultLanguageUnavailable = 'default_language_unavailable';
    case InstanceNameDropped = 'instance_name_dropped';
    case ModuleEmpty = 'module_empty';
    case UsesRetiredList = 'uses_retired_list';

    public function isBlocking(): bool
    {
        return ! in_array($this, [
            self::ReplacementBaseChanged,
            self::TextStale,
            self::DefaultLanguageUnavailable,
            self::InstanceNameDropped,
            self::ModuleEmpty,
            self::UsesRetiredList,
        ], true);
    }

    /** @param  array<string, scalar|list<scalar>>  $params */
    public function problem(array $params = []): DefinitionProblem
    {
        return new DefinitionProblem($this, $params);
    }
}

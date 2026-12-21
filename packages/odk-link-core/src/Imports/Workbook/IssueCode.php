<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/**
 * Every code an import can report, with its severity and where it comes from. The value is the stored code
 * and the key of its sentence, `odk-link::import.issues.{value}`.
 *
 * Adding a code: a case here, its arm in severity(), its sentence in resources/lang/en/import.php and a
 * test of the rule that raises it. `tests/Unit/Imports/Workbook/IssueTranslationsTest.php` holds the three
 * together.
 */
enum IssueCode: string
{
    // The reader.
    case FileUnreadable = 'file_unreadable';
    case TooManyRows = 'too_many_rows';
    case SheetMissing = 'sheet_missing';
    case SheetEmpty = 'sheet_empty';
    case SheetIgnored = 'sheet_ignored';

    // The parser.
    case SettingsSheetMissing = 'settings_sheet_missing';
    case ColumnMissing = 'column_missing';
    case ColumnDuplicate = 'column_duplicate';
    case ColumnWithoutHeader = 'column_without_header';
    case ColumnIgnored = 'column_ignored';
    case FormulaCell = 'formula_cell';
    case LanguageUnknown = 'language_unknown';
    case LanguageHeaderMalformed = 'language_header_malformed';
    case LanguageUnspecified = 'language_unspecified';
    case DuplicateTextColumn = 'duplicate_text_column';
    case DefaultLanguageUnknown = 'default_language_unknown';

    // The validator.
    case ModuleMissing = 'module_missing';
    case ModuleNotContiguous = 'module_not_contiguous';
    case StructureCrossesModule = 'structure_crosses_module';
    case UnclosedBegin = 'unclosed_begin';
    case UnbalancedEnd = 'unbalanced_end';
    case MismatchedEnd = 'mismatched_end';
    case TypeMissing = 'type_missing';
    case NameMissing = 'name_missing';
    case NameInvalid = 'name_invalid';
    case ValueTooLong = 'value_too_long';
    case DuplicateQuestionName = 'duplicate_question_name';
    case OrOtherUnsupported = 'or_other_unsupported';
    case SelectWithoutList = 'select_without_list';
    case ChoiceListMissing = 'choice_list_missing';
    case FileNameMissing = 'file_name_missing';
    case ChoiceListNameMissing = 'choice_list_name_missing';
    case ChoiceNameMissing = 'choice_name_missing';
    case DuplicateChoice = 'duplicate_choice';
    case UnusedChoiceList = 'unused_choice_list';
    case LabelMissing = 'label_missing';
    case ChoiceLabelMissing = 'choice_label_missing';
    case LabelMissingInLanguage = 'label_missing_in_language';

    // The import plan, which needs the database and runs only in the import job.
    case VariableTypeConflict = 'variable_type_conflict';
    case AttachmentUnlinked = 'attachment_unlinked';
    case AttachmentUnreferenced = 'attachment_unreferenced';
    case PossibleRename = 'possible_rename';
    case OwnerCollision = 'owner_collision';
    case ContentRetained = 'content_retained';
    case SourceTextRemoved = 'source_text_removed';
    case MappingPathAbsent = 'mapping_path_absent';

    // ODK Central's own check of the workbook.
    case CentralError = 'central_error';
    case CentralWarning = 'central_warning';
    case CentralCheckSkipped = 'central_check_skipped';

    public function severity(): IssueSeverity
    {
        return match ($this) {
            self::SheetIgnored,
            self::SettingsSheetMissing,
            self::ColumnWithoutHeader,
            self::ColumnIgnored,
            self::FormulaCell,
            self::UnusedChoiceList,
            self::LabelMissing,
            self::ChoiceLabelMissing,
            self::LabelMissingInLanguage,
            self::AttachmentUnlinked,
            self::AttachmentUnreferenced,
            self::PossibleRename,
            self::OwnerCollision,
            self::ContentRetained,
            self::SourceTextRemoved,
            self::MappingPathAbsent,
            self::CentralWarning,
            self::CentralCheckSkipped => IssueSeverity::Warning,
            default => IssueSeverity::Error,
        };
    }

    public function source(): IssueSource
    {
        return match ($this) {
            self::CentralError, self::CentralWarning, self::CentralCheckSkipped => IssueSource::Central,
            default => IssueSource::Local,
        };
    }

    /** @param  array<string, scalar|list<scalar>|null>  $params */
    public function issue(?string $sheet = null, ?int $row = null, ?string $column = null, array $params = []): WorkbookIssue
    {
        return new WorkbookIssue($this->value, $this->severity(), $this->source(), $sheet, $row, $column, $params);
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/**
 * A change an owner asked for under a template is not allowed. The message is safe to show and names no
 * owner. Nothing was written.
 */
class OwnerContentRefused extends RuntimeException
{
    public const string SELECTION_INCOMPLETE = 'selection_incomplete';

    public const string SELECTION_UNKNOWN_MODULE = 'selection_unknown_module';

    public const string MODULE_MANDATORY = 'module_mandatory';

    public const string ADDING_NOT_ALLOWED = 'adding_not_allowed';

    public const string HIDING_NOT_ALLOWED = 'hiding_not_allowed';

    public const string CHOICE_NAME_INVALID = 'choice_name_invalid';

    public const string CHOICE_NAME_TAKEN = 'choice_name_taken';

    public const string NOT_OWNER_CHOICE = 'not_owner_choice';

    public const string NOT_TEMPLATE_CHOICE = 'not_template_choice';

    public const string LIST_RETIRED = 'list_retired';

    public const string CONTENT_UNBALANCED = 'content_unbalanced';

    public const string REPLACEMENT_EMPTY = 'replacement_empty';

    public const string QUESTION_NAME_INVALID = 'question_name_invalid';

    public const string QUESTION_NAME_TAKEN = 'question_name_taken';

    public const string QUESTION_TYPE_MISSING = 'question_type_missing';

    public const string TEXT_FIELD_UNKNOWN = 'text_field_unknown';

    public const string LANGUAGE_UNKNOWN = 'language_unknown';

    public const string LIST_UNKNOWN = 'list_unknown';

    public const string MODULE_NOT_REPLACEABLE = 'module_not_replaceable';

    public const string REPLACEMENT_EXISTS = 'replacement_exists';

    public const string NO_REPLACEMENT = 'no_replacement';

    public const string NOT_OWNER_MODULE = 'not_owner_module';

    public const string MODULE_KEY_INVALID = 'module_key_invalid';

    public const string MODULE_KEY_TAKEN = 'module_key_taken';

    public const string HOST_MANAGED = 'host_managed';

    public const string STRUCTURE_ROW = 'structure_row';

    public const string NOT_OWNER_QUESTION = 'not_owner_question';

    public const string LIST_NAME_INVALID = 'list_name_invalid';

    public const string LIST_NAME_TAKEN = 'list_name_taken';

    public const string NOT_OWNER_LIST = 'not_owner_list';

    public const string LIST_IN_USE = 'list_in_use';

    public const string MODULE_NOT_IN_WORKBOOK = 'module_not_in_workbook';

    public const string MAPPING_PATH_UNKNOWN = 'mapping_path_unknown';

    public const string MAPPING_TABLE_NOT_PERMITTED = 'mapping_table_not_permitted';

    public const string VARIABLE_TYPE_CONFLICT = 'variable_type_conflict';

    /**
     * @param  array<string, scalar>  $params  For the sentence. Text a user typed: escape it when shown as HTML.
     * @param  list<array{reason: string, params: array<string, scalar>}>  $problems  Every reason, when content was refused for more than one.
     */
    public function __construct(private readonly string $reason, public readonly array $params = [], public readonly array $problems = [])
    {
        parent::__construct((string) __("odk-link::forms.refusals.{$reason}", $params));
    }

    /**
     * Content refused for every reason in the list. The first is the exception's own reason and message.
     *
     * @param  non-empty-list<array{reason: string, params: array<string, scalar>}>  $problems
     */
    public static function forContent(array $problems): self
    {
        return new self($problems[0]['reason'], $problems[0]['params'], $problems);
    }

    /** @return list<string> Every reason's sentence. */
    public function messages(): array
    {
        if ($this->problems === []) {
            return [$this->getMessage()];
        }

        return array_map(fn (array $problem): string => (string) __("odk-link::forms.refusals.{$problem['reason']}", $problem['params']), $this->problems);
    }

    /** @param  array<string, scalar>  $params */
    public static function because(string $reason, array $params = []): self
    {
        return new self($reason, $params);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

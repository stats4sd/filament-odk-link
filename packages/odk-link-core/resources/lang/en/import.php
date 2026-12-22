<?php

return [

    // Why an uploaded file was refused before anything read it.
    'upload' => [
        'missing' => 'No file was received. Choose the workbook and upload it again.',
        'not_xlsx' => 'The file must be an Excel workbook whose name ends in .xlsx.',
        'too_large' => 'The file is larger than the :max KB a workbook may be.',
        'empty' => 'The file is empty.',
    ],

    // Why an action on a template, a module or a form was refused. No sentence names an owner.
    'refusals' => [
        'withdrawn' => 'This template has been withdrawn, so no new form can be made from it.',
        'not_imported' => 'This template has no imported workbook yet, so no form can be made from it.',
        'not_eligible' => 'This template is not available to this owner.',
        'owner_module' => 'This module belongs to an owner, not to the template, so it has no settings to change.',
        'replacements_exist' => '{1} One owner has replaced this module, so it must stay replaceable.|[2,*] :count owners have replaced this module, so it must stay replaceable.',
    ],

    // One sentence per issue code. The parameters hold text typed by the workbook's author, and for the
    // `central_` codes text from ODK Central: escape the sentence when it is shown as HTML.
    'issues' => [
        'unknown' => 'The workbook has a problem that this version cannot describe.',

        'file_unreadable' => 'The file could not be read as an Excel workbook. Save it again as .xlsx, without a password, and upload it again.',
        'too_many_rows' => 'The workbook has more than :limit rows in its survey and choices sheets together.',
        'sheet_missing' => 'The workbook has no sheet named ":sheet". Sheet names are lower case, with no spaces. Closest sheet found: :found.',
        'sheet_empty' => 'The ":sheet" sheet has no rows under its headers.',
        'sheet_ignored' => 'The ":sheet" sheet is not imported.',

        'settings_sheet_missing' => 'The workbook has no "settings" sheet, so the stored settings are kept.',
        'column_missing' => 'The ":sheet" sheet has no ":column" column.',
        'column_duplicate' => 'The ":sheet" sheet has the column ":column" more than once (columns :columns).',
        'column_without_header' => 'The ":sheet" sheet has values in columns with no header (:columns). They are not imported.',
        'column_ignored' => 'The ":column" column of the ":sheet" sheet is not imported. An administrator sets this on the platform.',
        'formula_cell' => 'The ":sheet" sheet has formulas (:cells). The formula text is imported, not its result.',
        'language_unknown' => 'The language ":language" (:tag) is not installed. Columns: :columns.',
        'language_header_malformed' => 'The column ":column" does not name its language as "Name (tag)", for example "label::French (fr)".',
        'language_unspecified' => 'These columns name no language and the settings sheet has no default_language: :columns.',
        'duplicate_text_column' => 'More than one column holds the :field in the language :tag: :columns.',
        'default_language_unknown' => 'The default_language ":value" is not written as "Name (tag)" or is not a language of any column.',

        'module_missing' => 'Every row needs a module. The module cell is empty on rows :rows.',
        'module_not_contiguous' => 'The rows of the module ":module" are not together. It starts again on rows :rows.',
        'structure_crosses_module' => 'The group or repeat ":name" is opened in one module and closed in another (rows :rows).',
        'unclosed_begin' => 'The :type ":name" is never closed.',
        'unbalanced_end' => 'Row :row has an :type with nothing open to close.',
        'mismatched_end' => 'Row :row has an :found where ":name" needs an :expected.',
        'type_missing' => 'The type is empty on rows :rows.',
        'name_missing' => 'The name is empty on rows :rows.',
        'name_invalid' => 'The name ":name" is not valid. A name starts with a letter or underscore and holds only letters, digits, underscores, hyphens and full stops.',
        'value_too_long' => 'The :what ":value…" is longer than :limit characters.',
        'duplicate_question_name' => 'The name ":name" is used more than once (rows :rows). Names are unique in the whole workbook.',
        'or_other_unsupported' => 'The question ":name" uses or_other, which is not supported. Add an "other" choice to the list and a follow-up question instead.',
        'select_without_list' => 'The question ":name" does not name a choice list.',
        'choice_list_missing' => 'The question ":name" uses the choice list ":list", which is not in the choices sheet.',
        'file_name_missing' => 'The question ":name" does not name its file.',
        'choice_list_name_missing' => 'The list_name is empty on rows :rows of the choices sheet.',
        'choice_name_missing' => 'The list ":list" has choices with no name (rows :rows).',
        'duplicate_choice' => 'The list ":list" has the choice ":name" more than once (rows :rows).',
        'unused_choice_list' => 'No question uses the choice list ":list".',
        'label_missing' => 'The question ":name" has no label and no hint in any language.',
        'choice_label_missing' => 'The choice ":name" of the list ":list" has no label in any language.',
        'label_missing_in_language' => ':count items have a label in another language and none in :tag: :names.',

        'variable_type_conflict' => 'The question ":name" would change the type of the variable of the same name in the data table ":table" from :existing to :incoming.',
        'attachment_unlinked' => 'The file ":name" is needed by :referenced_by and has no source yet.',
        'attachment_unreferenced' => 'The file ":name" is no longer used by the workbook.',
        'possible_rename' => 'The :kind ":from" was removed and ":to" was added in ":in". If this is a rename, content that owners attached to ":from" did not move.',
        'owner_collision' => 'The :kind ":name" in ":in" now exists both in the template and for an owner.',
        'content_retained' => 'The :kind ":name" in ":in" left the workbook and is kept because owners depend on it.',
        'source_text_removed' => 'The :field of the :kind ":name" was removed in :tag. Owners have their own text for it, which is kept.',
        'mapping_path_absent' => 'The data table ":table" is mapped to ":path", which is no longer in the workbook.',

        'central_error' => 'ODK Central refused the workbook: :message',
        'central_warning' => 'ODK Central accepted the workbook with a warning: :message',
        'central_check_skipped' => 'ODK Central did not check this workbook (:reason).',
    ],

];

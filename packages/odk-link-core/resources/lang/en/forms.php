<?php

return [

    // Why a change an owner asked for was refused. No sentence names an owner. A parameter may hold text a
    // user typed: escape the sentence when it is shown as HTML.
    'refusals' => [
        'selection_incomplete' => 'The selection must name every module of the form once.',
        'selection_unknown_module' => 'The selection names a module that is not part of this form.',
        'module_mandatory' => 'The module ":module" is mandatory and cannot be left out.',
        'adding_not_allowed' => 'Choices cannot be added to this list.',
        'hiding_not_allowed' => 'Choices of this list cannot be hidden.',
        'choice_name_invalid' => 'A choice name must hold between 1 and 255 characters and no spaces.',
        'choice_name_taken' => 'The list already has a choice named ":name".',
        'not_owner_choice' => 'This choice belongs to the template and cannot be changed here. It can be hidden when the list allows it.',
        'not_template_choice' => 'Only a current choice of the template can be hidden.',
        'list_retired' => 'This list is no longer part of the template.',
        'content_unbalanced' => 'The groups and repeats of the content do not close in the order they open (row :position).',
        'replacement_empty' => 'The content must hold at least one question.',
        'question_name_invalid' => '":name" is not a valid question name: start with a letter or an underscore, then letters, digits, underscores, dots and hyphens.',
        'question_name_taken' => 'The form already has a question named ":name".',
        'question_type_missing' => 'The question ":name" has no type.',
        'text_field_unknown' => '":field" is not a text a question can have.',
        'language_unknown' => 'The language ":language" is not installed.',
        'list_unknown' => 'Neither the template nor this owner has a choice list named ":list".',
        'module_not_replaceable' => 'This module cannot be replaced.',
        'replacement_exists' => 'This owner already has its own content for this module.',
        'no_replacement' => 'This owner has no content of its own for this module.',
        'not_owner_module' => 'This module belongs to the template and cannot be changed here.',
        'module_key_invalid' => 'A module key starts with a letter or an underscore, then letters, digits, underscores, dots and hyphens, up to 100 characters.',
        'module_key_taken' => 'The form already has a module with the key ":key".',
        'host_managed' => 'This content is maintained by the platform and cannot be edited here.',
        'structure_row' => 'Groups and repeats cannot be added, changed or removed one row at a time.',
        'not_owner_question' => 'This question belongs to the template and cannot be changed here.',
        'list_name_invalid' => 'A choice list name starts with a letter or an underscore, then letters, digits, underscores, dots and hyphens.',
        'list_name_taken' => 'The form already has a choice list named ":list".',
        'not_owner_list' => 'This choice list belongs to the template and cannot be changed here.',
        'list_in_use' => 'This choice list is used by a question and cannot be removed.',
        'module_not_in_workbook' => 'The workbook has more than one module and none with the key ":key".',
        'mapping_path_unknown' => 'The template has no repeat at ":path".',
        'mapping_table_not_permitted' => 'This data table is not available to this template.',
        'variable_type_conflict' => 'The question ":name" is of type :incoming, and the data table already holds it as :existing.',

        // Why a deploy, a publish or a draft's test address was refused. The reasons of Exceptions\DeployRefused.
        'form_closed' => 'This form is closed, so it cannot be sent to ODK Central.',
        'draft_not_current' => 'This form has no up-to-date draft on ODK Central to test. Send the draft first.',
    ],

    // One sentence per problem a form's validation can report. The parameters hold names typed by a
    // workbook's author or an owner: escape the sentence when it is shown as HTML.
    'module_workbook_invalid' => 'The workbook has errors, so the module was not replaced.',

    // Why a file for an attachment was refused before anything stored it.
    'attachment_upload' => [
        'unreadable' => 'The file could not be read. Upload it again.',
        'too_large' => 'The file is larger than the :max KB an attachment may be.',
    ],

    'problems' => [
        'form_empty' => 'The form has no question.',
        'duplicate_question_name' => 'The name ":name" is used by more than one question (modules: :modules). A name must be unique in the whole form.',
        'owner_collision' => 'The template now has a :kind named ":name" (in :in) and so does this owner. Rename or remove the owner\'s one.',
        'label_missing' => '":item" has no label in: :languages.',
        'choice_list_missing' => 'The question ":question" uses the choice list ":list", which is not available.',
        'choice_list_empty' => 'The choice list ":list" has no choice left in this form.',
        'unknown_reference' => 'The question ":question" refers to :names, which this form does not have.',
        'attachment_missing' => 'The file ":name" is used by :questions and has not been supplied.',
        'mapping_missing' => 'No data table is set for the answers at ":path".',
        'mapping_table_not_permitted' => 'The data table set for the answers at ":path" is not available to this owner.',
        'variable_type_conflict' => 'The question ":name" is of type :incoming, and the data table ":table" already holds it as :existing.',
        'attachment_source_unavailable' => 'The file ":name" (used by :questions) comes from an entity list, which cannot be sent to ODK Central yet.',
        'choice_list_csv_invalid' => 'The table for the file ":name" cannot be written as a CSV: it needs a "name" column, a different heading for each column, a text in every cell and rows as wide as the headings.',
        'replacement_base_changed' => 'The template\'s content of the module ":module" has changed since this owner replaced it.',
        'text_stale' => '{1} One text in the :in ":name" was written for a source text that has since changed.|[2,*] :count texts in the :in ":name" were written for a source text that has since changed.',
        'default_language_unavailable' => 'The template\'s default language is not one of this form\'s languages, so ":used" is the default.',
        'instance_name_dropped' => 'The template\'s instance name refers to a question this form does not have, so the default instance name is used.',
        'module_empty' => 'The module ":module" has no content.',
        'uses_retired_list' => 'The choice list ":list" is no longer part of the template and is kept only because this form still uses it.',
    ],

];

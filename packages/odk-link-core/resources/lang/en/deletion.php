<?php

return [

    'refused' => ':label cannot be deleted. :reasons',

    // For a delete the database stopped on a foreign key, when no named reason is known.
    'still_referenced' => 'This cannot be deleted because other records still depend on it.',

    // One sentence per blocker code. The count is the number of rows in the way.
    'blockers' => [
        'forms_exist' => '{1} One form uses it.|[2,*] :count forms use it.',
        'owner_content_exists' => '{1} One item belonging to an owner depends on it.|[2,*] :count items belonging to owners depend on it.',
        'operation_active' => 'Work on it is still in progress.',
        'submissions_exist' => '{1} It has one submission.|[2,*] It has :count submissions.',
        'submissions_on_central' => '{1} ODK Central holds one submission for it.|[2,*] ODK Central holds :count submissions for it.',
        'is_current' => 'It is the current revision of its template.',
        'builds_exist' => '{1} One form build was made from it.|[2,*] :count form builds were made from it.',
        'forms_use_module' => '{1} One form selects it.|[2,*] :count forms select it.',
        'template_content' => 'It is part of the template and is only replaced by an import.',
        'in_use' => '{1} One other item uses it.|[2,*] :count other items use it.',
        'records_exist' => '{1} One record has been collected.|[2,*] :count records have been collected.',
        'adopted_entities_exist' => '{1} It holds one entity created from a submission.|[2,*] It holds :count entities created from submissions.',
        'immutable_history' => 'A build is kept as the history of its form.',
    ],

];

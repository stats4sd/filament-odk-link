<?php

return [

    // What a user is told when an operation fails. Short, safe sentences: never an exception message.
    'failures' => [
        'timed_out' => 'The work stopped responding and was closed. Nothing more will happen until it is started again.',
        'dispatch_failed' => 'The work could not be queued. Nothing was changed. Please try again.',
        'unexpected' => 'Something went wrong. The details have been recorded for an administrator.',
        'owner_inactive' => 'The owner is no longer active, so the work was not carried out.',
        'subject_missing' => 'The item this work was for no longer exists.',
    ],

    'refusals' => [
        'already_running' => 'This is already in progress. Wait for it to finish before starting it again.',
        'owner_archiving' => 'This owner is being archived, so nothing else can be started for it.',
    ],

    'types' => [
        'template_import' => 'Template import',
        'deploy' => 'Draft deployment',
        'publish' => 'Publishing',
        'translation_import' => 'Translation import',
        'pull' => 'Submission download',
        'entity_list_sync' => 'Entity list sync',
        'archive' => 'Owner archive',
    ],

    'notifications' => [
        'failed_title' => ':type failed',
        'subject' => 'Item: :label.',
        'owner' => 'Owner: :name.',
        'operation' => 'Operation #:id.',
    ],

];

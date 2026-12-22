<?php

return [

    // What a user is told when an operation fails. Short, safe sentences: never an exception message.
    'failures' => [
        'timed_out' => 'The work stopped responding and was closed. Nothing more will happen until it is started again.',
        'dispatch_failed' => 'The work could not be queued. Nothing was changed. Please try again.',
        'unexpected' => 'Something went wrong. The details have been recorded for an administrator.',
        'owner_inactive' => 'The owner is no longer active, so the work was not carried out.',
        'subject_missing' => 'The item this work was for no longer exists.',
        'workbook_invalid' => 'The workbook has :errors problem(s) and was not imported. The template is unchanged.',
        'workbook_rejected_by_central' => 'ODK Central did not accept the workbook. The template is unchanged.',
        'central_check_unavailable' => 'The workbook could not be checked with ODK Central, so it was not imported. The template is unchanged.',
        'revision_missing' => 'The uploaded workbook is no longer stored. Upload it again.',

        // A request to ODK Central failed. The codes are the values of Central\CentralFailure.
        'central_not_configured' => 'ODK Central is not set up for this platform, so the work was not carried out.',
        'central_unreachable' => 'ODK Central could not be reached. Nothing was changed there by this step. Try again later.',
        'central_unavailable' => 'ODK Central is not responding normally. Try again later.',
        'central_authentication_failed' => 'ODK Central refused the platform\'s sign-in. An administrator needs to check the account.',
        'central_forbidden' => 'The platform\'s account on ODK Central is not allowed to do this.',
        'central_not_found' => 'ODK Central did not accept the request. The details have been recorded for an administrator.',
        'central_conflict' => 'ODK Central did not accept the request. The details have been recorded for an administrator.',
        'central_rejected' => 'ODK Central did not accept the request. The details have been recorded for an administrator.',
        'central_unexpected_response' => 'ODK Central answered in a way the platform does not understand.',

        // A project could not be given to an owner. The codes are the reasons of Exceptions\ProvisioningRefused.
        'project_missing_on_central' => 'The project for this owner no longer exists on ODK Central. An administrator needs to resolve this before anything else is sent.',
        'project_archived' => 'The project for this owner is archived on ODK Central.',
        'provisioning_busy' => 'The project for this owner is being set up on ODK Central by another request. Try again in a moment.',

        // A form could not be built. The codes are the reasons of Exceptions\BuildRefused.
        'form_invalid' => 'The form has :count problem(s) that must be fixed before it can be sent to ODK Central.',
        'build_inputs_changed' => 'A file of this form changed while it was being built. Try again.',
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
        'import_completed_title' => 'Template import finished',
        'import_completed_body' => 'Revision :revision of ":title" was imported.',
        'import_completed_unchanged' => 'Revision :revision of ":title" was stored. Its content is what the template already had, so nothing changed.',
        'import_completed_warnings' => 'It has :count warning(s) to review.',
    ],

];

<?php

use App\Models\Team;
use App\Models\User;
use App\OdkLink\ReferenceAdministrators;
use App\OdkLink\ReferenceAuthorizer;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

// config for Stats4sd/OdkLink
return [

    'models' => [
        // Explicit Eloquent classes implementing FormOwner and PlatformUser, with auto-incrementing integer keys.
        'form_owner' => env('ODK_FORM_OWNER_MODEL', Team::class),
        'user_model' => env('ODK_USER_MODEL', User::class),
    ],

    'contracts' => [
        // Decides every request. The package default denies everything; this app maps the abilities to its
        // Spatie permissions (see app/OdkLink/ReferenceAuthorizer.php and the README).
        'authorizer' => ReferenceAuthorizer::class,
        'submission_processor' => NullSubmissionProcessor::class,
        // The platform administrators told about failures that have no initiating user.
        'administrators' => ReferenceAdministrators::class,
        // Null selects the active provider's default: the headless null notifier or the Filament notifier.
        'operation_notifier' => null,
    ],

    'odk' => [
        // The base url of the ODK Central server, without the trailing '/'.
        'url' => env('ODK_URL'),

        // The platform's own account on ODK Central. It owns every form the platform publishes, so do not
        // use an account that a person also signs in with.
        'username' => env('ODK_USERNAME'),
        'password' => env('ODK_PASSWORD'),

        // Optional: an existing Central project to adopt as the shared project.
        'platform_project_id' => env('ODK_PLATFORM_PROJECT_ID'),
    ],

    'storage' => [
        // The one disk for workbooks, attachments and submission files. It must be private: the package
        // refuses the `public` disk, a disk with public visibility and a local root under public/.
        'disk' => env('ODK_LINK_DISK', 'odk-link'),
    ],

    'routes' => [
        // The authorised file download route, GET {prefix}/files/{uuid}. Disable it to serve files through
        // Stats4sd\OdkLink\Core\Actions\DownloadFile from your own controller.
        'enabled' => true,
        'prefix' => 'odk-link',
        'middleware' => ['web', 'auth'],
    ],

    'operations' => [
        // The queue connection and queue for operation jobs. Null uses the application's defaults. The
        // connection's retry_after must exceed the job timeout (540 seconds for the default running_timeout);
        // odk-link:check warns when it does not.
        'connection' => env('ODK_LINK_QUEUE_CONNECTION'),
        'queue' => env('ODK_LINK_QUEUE'),
        'queued_timeout' => 900,   // seconds an operation may wait for a worker
        'running_timeout' => 600,  // seconds between checkpoints before takeover
        // Schedules odk-link:close-expired-operations every minute. Needs the application scheduler to run.
        'close_expired_schedule' => true,
    ],

    'import' => [
        // The largest workbook an import accepts, and the most rows its survey and choices sheets may hold
        // together. Both are checked before the workbook is loaded.
        'max_file_kilobytes' => 10240,
        'max_rows' => 20000,
        // The most issues (errors first, then warnings) kept on the operation of one import. The rest are counted.
        'max_stored_issues' => 500,
    ],

    'notifications' => [
        'repeat_after' => 1440, // minutes before the same cause notifies again
    ],

    'languages' => [
        // Regional tags installed by odk-link:install-languages on top of ISO 639-1.
        'additional' => [], // 'fr-SN' => 'French (Senegal)'
    ],

    // Host-only, not read by the package: the name of the extra role the seeder gives the platform admin.
    'roles' => [
        'xlsform-admin' => env('XLSFORM_ADMIN_ROLE', 'admin'),
    ],
];

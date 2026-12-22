<?php

use Stats4sd\OdkLink\Core\Authorization\DenyAllAuthorizer;
use Stats4sd\OdkLink\Core\Support\NoAdministrators;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

// config for Stats4sd/OdkLink
return [

    'models' => [
        // Explicit Eloquent classes implementing FormOwner and PlatformUser, with auto-incrementing integer keys.
        'form_owner' => env('ODK_FORM_OWNER_MODEL'),
        'user_model' => env('ODK_USER_MODEL'),
    ],

    'contracts' => [
        // Decides every request. The default denies everything: bind your own OdkLinkAuthorizer, or the
        // opt-in Stats4sd\OdkLink\Core\Authorization\GateAuthorizer, to grant access.
        'authorizer' => DenyAllAuthorizer::class,
        'submission_processor' => NullSubmissionProcessor::class,
        // The platform administrators told about failures that have no initiating user.
        'administrators' => NoAdministrators::class,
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
        'disk' => env('ODK_LINK_DISK', 'local'),
    ],

    'routes' => [
        // The authorised file download route, GET {prefix}/files/{uuid}. Disable it to serve files through
        // Stats4sd\OdkLink\Core\Actions\DownloadFile from your own controller.
        'enabled' => true,
        'prefix' => 'odk-link',
        'middleware' => ['web', 'auth'],
    ],

    'languages' => [
        // Regional tags installed by odk-link:install-languages on top of ISO 639-1.
        'additional' => [], // 'fr-SN' => 'French (Senegal)'
    ],

];

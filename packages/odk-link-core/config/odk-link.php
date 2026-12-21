<?php

use Stats4sd\OdkLink\Core\Support\EmptyRoleResolver;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

// config for Stats4sd/OdkLink
return [

    'models' => [
        // Explicit Eloquent classes implementing FormOwner and PlatformUser.
        'form_owner' => env('ODK_FORM_OWNER_MODEL'),
        'user_model' => env('ODK_USER_MODEL'),
    ],

    'contracts' => [
        'submission_processor' => NullSubmissionProcessor::class,
        'role_resolver' => EmptyRoleResolver::class,
        // Null selects the active provider's default: the headless null notifier or the Filament notifier.
        'operation_notifier' => null,
    ],

    'odk' => [

        /**
         * The base url of the ODK Central server (without the trailing '/').
         */
        'url' => env('ODK_URL'),
        'base_endpoint' => env('ODK_URL', '') . '/v1',

        'platform_project_id' => env('ODK_PLATFORM_PROJECT_ID'),

        /**
         * Username and password for the main platform account
         * The platform requires a 'primary' user account on the ODK Central server to manage deployments of ODK forms.
         * This account will *own* every form published by the platform.
         *
         * We recommend not using an account that individuals typically use or have access to, to avoid mismatch between forms deployed and forms in the Laravel database.
         */
        'username' => env('ODK_USERNAME', ''),
        'password' => env('ODK_PASSWORD', ''),

    ],

    'storage' => [
        'xlsforms' => config('filesystem.default', 'local'),
        'media' => config('filesystem.default', 'local'),
    ],

];

<?php

use App\Models\Team;
use App\Models\User;
use App\OdkLink\ReferenceRoleResolver;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

// config for Stats4sd/OdkLink
return [

    'models' => [
        // Explicit Eloquent classes implementing FormOwner and PlatformUser.
        'form_owner' => env('ODK_FORM_OWNER_MODEL', Team::class),
        'user_model' => env('ODK_USER_MODEL', User::class),
    ],

    'odk' => [

        /**
         * The base url of the ODK Central server (without the trailing '/').
         */
        'url' => env('ODK_URL'),
        'base_endpoint' => env('ODK_URL', '').'/v1',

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
        'xlsforms' => env('ODK_XLSFORMS_DISK', 'public'),
        'media' => env('ODK_MEDIA_DISK', 'public'),
    ],

    'roles' => [
        // the role that a user must have in order to see *all* forms, and not just the ones owned by an entity linked to the user.
        'xlsform-admin' => env('XLSFORM_ADMIN_ROLE', 'admin'),
    ],

    'contracts' => [
        'submission_processor' => NullSubmissionProcessor::class,
        'role_resolver' => ReferenceRoleResolver::class,
        'operation_notifier' => null,
    ],
];

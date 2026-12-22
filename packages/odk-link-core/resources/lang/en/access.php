<?php

return [

    // Why something asked for an app user was refused. The reasons are those of Exceptions\AppUserRefused.
    // No sentence names an owner, and none ever holds a token.
    'refusals' => [
        'display_name_invalid' => 'A display name must hold between 1 and 255 characters.',
        'display_name_taken' => 'This project already has an app user with this display name.',
        'shared_has_every_form' => 'The shared app user reaches every published form of its owner. Its forms cannot be chosen.',
        'revoked' => 'This app user has been revoked and can no longer be changed.',
        'not_available' => 'This app user has no credential to show: it was revoked, or it has not been set up on ODK Central yet.',
    ],

];

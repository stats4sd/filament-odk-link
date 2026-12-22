<?php

/*
 * C5 design, section 6.3: an app user's token is the credential itself. It is read from a model or from ODK
 * Central's answer only inside the Central namespace, which stores it, and by the one action that hands it to
 * a device. Nothing else can put it in a log, an exception, an event or a screen. That the model hides and
 * encrypts it is held by `Unit/Models/AppUserTokenTest`.
 */

it('reads an app-user token only in the Central namespace and the credential action', function () {
    $reading = [];

    foreach (coreSourceFiles() as $path) {
        $source = (string) file_get_contents($path);

        // A property or an array key named token. A method call, `->token(`, is the session's, not an app user's.
        if (preg_match('/->token\b(?!\s*\()|\[\s*[\'"]token[\'"]\s*\]/', $source) === 1) {
            $reading[] = str_replace('\\', '/', substr($path, strpos($path, '/src/') + 5));
        }
    }

    $outside = array_values(array_filter($reading, fn (string $file) => ! str_starts_with($file, 'Central/')));

    expect($outside)->toBe(['Actions/ReadAppUserCredential.php'])
        ->and($reading)->toContain('Central/AppUserProvisioner.php');
});

it('never names a token in a log line or in an exception of the access code', function () {
    $naming = [];

    foreach (coreSourceFiles() as $path) {
        $source = (string) file_get_contents($path);

        if (preg_match('/(Log::\w+|throw new \w+|::because)\((?:[^;]*?)(->token\b(?!\s*\()|\$token\b)/s', $source) === 1) {
            $naming[] = str_replace('\\', '/', substr($path, strpos($path, '/src/') + 5));
        }
    }

    expect($naming)->toBe([]);
});

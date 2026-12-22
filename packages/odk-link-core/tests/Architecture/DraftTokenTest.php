<?php

/*
 * C6 design, section 6.4: a draft token lets anyone submit to a form's draft. It is kept encrypted inside a
 * build's `progress`, written by the deployer in the Central namespace and read by the one action that hands
 * it to a device. `Forms\FormState` only asks whether a build has one, in SQL, and never reads its value.
 */

it('names the draft token only in the Central namespace, the credential action and the state that asks whether one exists', function () {
    $naming = [];

    foreach (coreSourceFiles() as $path) {
        if (preg_match('/draft_?token/i', (string) file_get_contents($path)) === 1) {
            $naming[] = str_replace('\\', '/', substr($path, strpos($path, '/src/') + 5));
        }
    }

    $outside = array_values(array_filter($naming, fn (string $file) => ! str_starts_with($file, 'Central/')));
    sort($outside);

    expect($outside)->toBe(['Actions/ReadDraftCredential.php', 'Forms/FormState.php'])
        ->and($naming)->toContain('Central/DraftDeployer.php');
});

it('only asks whether a build has a draft token where a state is read, and never selects its value', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Forms/FormState.php');

    preg_match_all('/^.*draft_?token.*$/im', $source, $lines);

    expect($lines[0])->not->toBe([]);

    foreach ($lines[0] as $line) {
        expect($line)->toMatch('/json_contains_path|draft_has_token/');
    }
});

it('never names a draft token in a log line, an exception or an event', function () {
    $naming = [];

    foreach (coreSourceFiles() as $path) {
        $source = (string) file_get_contents($path);
        $file = str_replace('\\', '/', substr($path, strpos($path, '/src/') + 5));

        if (preg_match('/(Log::\w+|throw new \w+|::because|::missingKey)\((?:[^;]*?)(->draftToken\b|\$draftToken\b|\$stored\b)/s', $source) === 1
            || (str_starts_with($file, 'Events/') && preg_match('/token/i', $source) === 1)) {
            $naming[] = $file;
        }
    }

    expect($naming)->toBe([]);
});

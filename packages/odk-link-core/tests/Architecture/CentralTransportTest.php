<?php

/*
 * C5 design, section 3.1: one request path to ODK Central. Only the client and the session it signs in with
 * send anything, so the timeouts, the retry rule, the redaction and the typed failure cannot be passed by.
 */

it('sends requests only from the ODK Central client and its sessions', function () {
    $sending = [];

    foreach (coreSourceFiles() as $path) {
        $source = (string) file_get_contents($path);

        if (preg_match('/\bHttp::|Illuminate\\\\Support\\\\Facades\\\\Http\b|Illuminate\\\\Http\\\\Client\\\\Factory\b|GuzzleHttp\\\\Client\b|\bcurl_exec\(/', $source) === 1) {
            $sending[] = str_replace('\\', '/', substr($path, strpos($path, '/src/') + 5));
        }
    }

    sort($sending);

    expect($sending)->toBe(['Central/CentralClient.php', 'Central/CentralSessions.php']);
});

it('lets nothing outside the Central namespace build a request path of ODK Central', function () {
    $building = array_filter(coreSourceFiles(), function (string $path) {
        if (str_contains($path, '/src/Central/')) {
            return false;
        }

        return preg_match('#[\'"]/?(v1/)?projects/#', (string) file_get_contents($path)) === 1;
    });

    expect(array_values($building))->toBe([]);
});

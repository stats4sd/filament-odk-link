<?php

/*
 * C6 design, section 3.1: a build's row is made in one place and moved on in one other. `FormBuilder`
 * inserts it; `BuildProgress` is the only writer of `step`, `progress`, `schema`, `deployed_at` and
 * `published_at`. Deleting a form removes its builds with it, in `Deletion\`.
 */

/** @return array<string, string> Relative path => source without comments, for every file under `src`. */
function coreSources(): array
{
    $root = dirname(__DIR__, 2);
    $sources = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src")) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen($root) + 1)] = php_strip_whitespace($file->getPathname());
        }
    }

    ksort($sources);

    return $sources;
}

it('makes a build only in the form builder', function () {
    $making = array_keys(array_filter(coreSources(), fn (string $source): bool => preg_match('/new FormBuild\b|FormBuild::(create|forceCreate|insert|upsert|firstOrCreate|updateOrCreate)\b|FormBuild::query\(\)[^;]*->(create|insert|upsert|firstOrCreate|updateOrCreate)\(/', $source) === 1));

    expect($making)->toBe(['src/Forms/Build/FormBuilder.php']);
});

it('names the builds table only where a build is written, deleted or counted', function () {
    $naming = array_keys(array_filter(coreSources(), fn (string $source): bool => str_contains($source, 'odk_form_builds')));

    expect($naming)->toBe([
        'src/Deletion/OwnerTemplateContent.php',
        'src/Forms/Build/BuildProgress.php',
        'src/Models/FormBuild.php',
        'src/Models/TemplateRevision.php',
        'src/OdkLinkCoreServiceProvider.php',
    ]);
});

it('changes a build only in the build progress', function () {
    $violations = [];

    foreach (coreSources() as $path => $source) {
        if (in_array($path, ['src/Forms/Build/BuildProgress.php', 'src/Forms/Build/FormBuilder.php', 'src/Models/FormBuild.php'], true)) {
            continue;
        }

        // A build in hand is only ever read: no save, update, fill or assignment to one of its columns.
        if (preg_match('/\$(build|draft|published|pending)->(save|saveQuietly|update|forceFill|fill|increment|touch|delete)\(/', $source) === 1
            || preg_match('/\$build->(step|progress|schema|deployed_at|published_at)\s*=[^=]/', $source) === 1
            || preg_match('/FormBuild::query\(\)[^;]*->(update|delete|increment)\(/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

it('saves nothing in the form builder after the insert', function () {
    $source = coreSources()['src/Forms/Build/FormBuilder.php'];

    expect(substr_count($source, '->save()'))->toBe(1)
        ->and($source)->not->toContain('->update(', 'forceFill(', 'Http::', 'Storage::', 'addMedia');
});

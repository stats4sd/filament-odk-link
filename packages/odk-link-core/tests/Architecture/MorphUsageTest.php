<?php

use Stats4sd\OdkLink\Core\Tests\Architecture\MorphUsage;

/*
 * Design section 3.2: package code never calls associate(), getMorphClass() or a morphMany write with a host
 * model. Media relations come from the media library's own trait and are covered by MorphAliasesTest.
 */

it('never writes a polymorphic type through a call that could carry a host model', function () {
    $root = dirname(__DIR__, 2);
    $violations = [];

    foreach (['src', 'database'] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}"));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);

            foreach (MorphUsage::violations(file_get_contents($file->getPathname())) as $violation) {
                $violations[] = "{$relative}: {$violation}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('writes the owner subject literal in one place only', function () {
    $root = dirname(__DIR__, 2);
    $filesNamingTheLiteral = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src")) as $file) {
        if ($file->isFile() && str_contains(php_strip_whitespace($file->getPathname()), "'odk_owner'")) {
            $filesNamingTheLiteral[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    expect($filesNamingTheLiteral)->toBe(['src/Operations/OperationSubject.php']);
});

it('recognises each forbidden call and ignores comments and package morph relations', function (string $source) {
    expect(MorphUsage::violations($source))->not->toBeEmpty();
})->with([
    'associate' => '<?php $note->notable()->associate($team);',
    'getMorphClass' => '<?php $type = $owner->getMorphClass();',
    'static getMorphClass' => '<?php $type = Team :: getMorphClass ();',
    'morphMany to a host model' => '<?php return $this->morphMany($ownerClass, "subject");',
    'morphToMany' => '<?php return $this->morphToMany(Tag::class, "taggable");',
]);

it('accepts the package\'s own polymorphic relations', function () {
    $source = <<<'PHP'
    <?php
    // $owner->getMorphClass() is never called.
    /** associate() is forbidden. */
    return [$this->morphMany(Text::class, 'item'), $this->morphMany(Operation::class, 'subject'), $this->morphTo()];
    PHP;

    expect(MorphUsage::violations($source))->toBe([]);
});

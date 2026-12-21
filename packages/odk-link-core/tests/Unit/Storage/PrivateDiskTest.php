<?php

use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

/*
 * P24, P30 / L84: every package file is stored on the one configured private disk, whatever the media
 * library's default is. The public-disk validation codes are in Host/HostConfigurationTest.
 */

dataset('media models', fn () => collect(MorphAliases::MAP)->filter(fn (string $class) => is_a($class, HasMedia::class, true))->values()->all());

it('holds files on exactly the five owning models', function () {
    $mediaModels = collect(MorphAliases::MAP)->filter(fn (string $class) => is_a($class, HasMedia::class, true))->values()->all();

    expect($mediaModels)->toEqualCanonicalizing([TemplateRevision::class, TemplateAttachment::class, FormBuild::class, SubmissionAttachment::class, Operation::class]);
});

it('declares the configured disk on every collection, with no conversion and no responsive image', function (string $modelClass) {
    config()->set('filesystems.disks.vault', ['driver' => 'local', 'root' => storage_path('app/vault')]);
    config()->set('odk-link.storage.disk', 'vault');
    config()->set('media-library.disk_name', 'public');
    $model = new $modelClass;
    $model->registerAllMediaConversions();

    expect($model->getRegisteredMediaCollections())->not->toBeEmpty()
        ->and($model->getRegisteredMediaCollections()->pluck('diskName')->unique()->all())->toBe(['vault'])
        ->and($model->getRegisteredMediaCollections()->pluck('generateResponsiveImages')->unique()->all())->toBe([false])
        ->and($model->mediaConversions)->toBe([]);
})->with('media models');

it('stores every file on the configured disk and nothing on the public disk', function () {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $owner = Team::factory()->create();

    $stored = collect(StoredFiles::owningModels())->map(fn (array $case) => $case[1]($owner)[0]);

    expect($stored->pluck('disk')->unique()->all())->toBe(['local'])
        ->and($stored->pluck('conversions_disk')->unique()->all())->toBe(['local'])
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('local')->allFiles())->toHaveCount(6);

    $stored->each(fn ($media) => Storage::disk('local')->assertExists($media->getPathRelativeToRoot()));
});

it('refuses to name a disk when the configured one is missing or publicly readable', function (mixed $disk, string $code) {
    config()->set('odk-link.storage.disk', $disk);

    expect(fn () => OdkLinkStorage::disk())->toThrow(fn (MissingPrecondition $exception) => expect($exception->preconditionCode())->toBe($code));
    expect(fn () => (new FormBuild)->getRegisteredMediaCollections())->toThrow(MissingPrecondition::class);
})->with([
    'not set' => [null, 'storage.disk.missing'],
    'an unknown disk' => ['backups', 'storage.disk.missing'],
    'the public disk' => ['public', 'storage.disk.public'],
]);

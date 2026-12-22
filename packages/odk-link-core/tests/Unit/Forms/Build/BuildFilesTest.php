<?php

/*
 * C6 design, section 3.1 (steps after the snapshot) and 3.7: a build's workbook and files are stored once,
 * as its own private media, and are completed by whichever run finds them missing.
 *
 * - L37: two builds never share a generated file.
 * - L89: a file replaced between the snapshot and the copy is `build_inputs_changed`, never a silent mix.
 */

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Forms\Build\BuildSnapshot;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;

beforeEach(fn () => prepareImports());

/** @return array<string, string> Attachment name => SHA-256 of the stored bytes, for one build. */
function storedAttachments(FormBuild $build): array
{
    $stored = [];

    foreach (DB::table('media')->where('model_type', 'odk_form_build')->where('model_id', $build->id)->where('collection_name', FormBuild::ATTACHMENTS_COLLECTION)->orderBy('id')->get() as $media) {
        $path = app(BuildFiles::class)->localCopy($build, json_decode($media->custom_properties, true)[BuildFiles::NAME_PROPERTY]);
        $stored[json_decode($media->custom_properties, true)[BuildFiles::NAME_PROPERTY]] = hash_file('sha256', $path);
        unlink($path);
    }

    ksort($stored);

    return $stored;
}

function storeFilesOf(BuildSnapshot $snapshot): void
{
    app(BuildFiles::class)->store($snapshot->build, $snapshot->inputs);
}

it('stores the workbook and each file the build sends, once, on the private disk', function () {
    [$form] = buildableForm();
    $snapshot = snapshotOf($form);
    $build = $snapshot->build;

    storeFilesOf($snapshot);
    $media = DB::table('media')->where('model_id', $build->id)->where('model_type', 'odk_form_build')->orderBy('id')->get();
    storeFilesOf($snapshot);

    $workbook = app(BuildFiles::class)->find($build);
    $copy = app(BuildFiles::class)->localCopy($build);
    $settings = (new WorkbookReader)->read($copy)->sheets['settings'];
    unlink($copy);

    expect(DB::table('media')->where('model_id', $build->id)->where('model_type', 'odk_form_build')->orderBy('id')->get()->all())->toEqual($media->all())
        ->and($media->pluck('collection_name')->all())->toBe([FormBuild::WORKBOOK_COLLECTION, FormBuild::ATTACHMENTS_COLLECTION, FormBuild::ATTACHMENTS_COLLECTION, FormBuild::ATTACHMENTS_COLLECTION])
        ->and($media->pluck('disk')->unique()->all())->toBe([config('odk-link.storage.disk')])
        ->and($workbook->file_name)->toBe("{$form->central_form_id}-1.xlsx")
        ->and(array_values($settings->rows[0]->cells))->toContain($form->central_form_id, $build->central_version)
        ->and(storedAttachments($build))->toBe([
            'farms.csv' => hash('sha256', 'bytes of farms.csv'),
            'logo.png' => hash('sha256', 'bytes of logo.png'),
            'villages.csv' => collect($snapshot->inputs->attachments)->firstWhere('name', 'villages.csv')->sha256,
        ])
        ->and(app(BuildFiles::class)->find($build, 'logo.png')->custom_properties)->toMatchArray(['attachment' => 'logo.png', 'sha256' => hash('sha256', 'bytes of logo.png'), 'md5' => md5('bytes of logo.png')])
        ->and(app(BuildFiles::class)->find($build, 'no-such-file.csv'))->toBeNull()
        ->and(fn () => app(BuildFiles::class)->localCopy($build, 'no-such-file.csv'))->toThrow(ModelNotFoundException::class);
});

it('finds a file by its own name when the stored file name had to be cleaned', function () {
    [$form, $template] = buildableForm();
    DB::table('odk_template_attachments')->where('template_id', $template->id)->where('name', 'logo.png')->update(['name' => 'our logo (v2).png']);
    DB::table('odk_texts')->where('text', 'logo.png')->update(['text' => 'our logo (v2).png']);
    supplyFile($template, 'our logo (v2).png', 'a logo');
    $snapshot = snapshotOf($form);

    storeFilesOf($snapshot);

    expect(array_column($snapshot->inputs->attachments, 'name'))->toContain('our logo (v2).png')
        ->and(array_keys(storedAttachments($snapshot->build)))->toContain('our logo (v2).png')
        ->and(app(BuildFiles::class)->find($snapshot->build, 'our logo (v2).png'))->not->toBeNull();
});

it('completes the files of a build whose worker died', function () {
    [$form] = buildableForm();
    $first = snapshotOf($form);
    storeFilesOf($first);
    $complete = storedAttachments($first->build);
    // The worker died after the workbook and one file: the build row is committed, two files are not there.
    app(BuildFiles::class)->find($first->build, 'logo.png')->delete();
    app(BuildFiles::class)->find($first->build, 'villages.csv')->delete();
    $kept = DB::table('media')->where('model_id', $first->build->id)->where('model_type', 'odk_form_build')->pluck('id')->all();

    $again = snapshotOf($form);
    storeFilesOf($again);

    expect($again->reused)->toBeTrue()
        ->and(storedAttachments($first->build))->toBe($complete)
        ->and(DB::table('media')->where('model_id', $first->build->id)->where('model_type', 'odk_form_build')->whereIn('id', $kept)->count())->toBe(2);
});

it('refuses with build_inputs_changed when a file was replaced after the snapshot', function () {
    [$form, $template] = buildableForm();
    $snapshot = snapshotOf($form);

    supplyFile($template, 'logo.png', 'a newer picture');

    try {
        storeFilesOf($snapshot);
        $this->fail('The replaced file was stored.');
    } catch (BuildRefused $refused) {
    }

    $failure = OperationFailure::fromThrowable($refused);

    expect($refused->reason())->toBe('build_inputs_changed')
        ->and($refused->validation())->toBeNull()
        ->and([$failure->code, $failure->params])->toBe(['build_inputs_changed', ['name' => 'logo.png']])
        ->and(app(BuildFiles::class)->find($snapshot->build, 'logo.png'))->toBeNull();

    // The next run takes a new snapshot, which is a new build with the new file.
    $this->travel(1)->seconds();
    $next = snapshotOf($form);
    storeFilesOf($next);

    expect($next->reused)->toBeFalse()
        ->and(storedAttachments($next->build)['logo.png'])->toBe(hash('sha256', 'a newer picture'));
});

it('refuses with build_inputs_changed when the bytes on the disk are not the ones the snapshot hashed', function () {
    [$form, $template] = buildableForm();
    $snapshot = snapshotOf($form);
    $media = templateAttachment($template, 'farms.csv')->getFirstMedia('file');

    Storage::disk($media->disk)->put($media->getPathRelativeToRoot(), 'changed beside the platform');

    expect(fn () => storeFilesOf($snapshot))->toThrow(fn (BuildRefused $refused) => expect($refused->params)->toBe(['name' => 'farms.csv']));
});

it('never shares a generated file between two builds', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);
    $first = snapshotOf($form);
    $second = snapshotOf($other);

    storeFilesOf($first);
    storeFilesOf($second);

    $paths = fn (FormBuild $build): array => FormBuild::query()->findOrFail($build->id)->getMedia('*')->map->getPathRelativeToRoot()->all();
    $templateFile = templateAttachment($template, 'logo.png')->getFirstMedia('file');

    expect($paths($first->build))->toHaveCount(4)
        ->and(array_intersect($paths($first->build), $paths($second->build)))->toBe([])
        ->and($paths($first->build))->not->toContain($templateFile->getPathRelativeToRoot())
        ->and(storedAttachments($first->build))->toBe(storedAttachments($second->build));

    // Removing one build's files, or replacing the template's, leaves the other build's bytes as they were.
    FormBuild::query()->findOrFail($first->build->id)->clearMediaCollection(FormBuild::ATTACHMENTS_COLLECTION);
    supplyFile($template, 'logo.png', 'a newer picture');

    expect(storedAttachments($second->build)['logo.png'])->toBe(hash('sha256', 'bytes of logo.png'));
});

<?php

/* C6 design, section 3.1: `BuildProgress` is the only writer of what changes on a build after it is made. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Forms\Build\BuildProgress;
use Stats4sd\OdkLink\Core\Models\FormBuild;

it('moves the step forward only', function () {
    $build = FormBuild::factory()->built()->create();
    $progress = app(BuildProgress::class);

    $progress->reach($build, BuildStep::AttachmentsDone);
    $progress->reach($build, BuildStep::Uploaded);

    expect($build->step)->toBe(BuildStep::AttachmentsDone)
        ->and($build->fresh()->step)->toBe(BuildStep::AttachmentsDone);

    $progress->reach($build, BuildStep::DraftRestored);

    expect($build->fresh()->step)->toBe(BuildStep::DraftRestored);
});

it('merges the keys it is given into progress, and removes a key given as null', function () {
    $build = FormBuild::factory()->built()->create(['progress' => ['attachments' => ['logo.png' => 'done']]]);
    $progress = app(BuildProgress::class);

    $progress->reach($build, BuildStep::Uploaded, ['draft_token' => 'sealed', 'warnings' => ['one']]);
    $progress->reach($build, BuildStep::Uploaded, ['warnings' => null]);

    expect($build->progress)->toBe($build->fresh()->progress)
        ->and($build->fresh()->progress)->toEqualCanonicalizing(['attachments' => ['logo.png' => 'done'], 'draft_token' => 'sealed']);
});

it('writes the schema once', function () {
    $build = FormBuild::factory()->built()->create();
    $progress = app(BuildProgress::class);

    $progress->recordSchema($build, [['path' => '/hh_size', 'type' => 'int']]);
    $progress->recordSchema($build, [['path' => '/other', 'type' => 'string']]);

    expect($build->schema)->toBe([['path' => '/hh_size', 'type' => 'int']])
        ->and($build->fresh()->schema)->toBe([['path' => '/hh_size', 'type' => 'int']]);
});

it('records the first deploy and the first publish, and never moves them', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $build = FormBuild::factory()->built()->create();
    $progress = app(BuildProgress::class);

    $progress->recordDeployed($build);
    $this->travelTo('2026-03-02 09:00:00');
    $progress->recordPublished($build);
    $this->travelTo('2026-03-03 09:00:00');
    $progress->recordDeployed($build);
    $progress->recordPublished($build);

    expect($build->deployed_at->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($build->fresh()->deployed_at->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($build->fresh()->published_at->toDateTimeString())->toBe('2026-03-02 09:00:00');
});

it('leaves what the build recorded, and every other build, as they were', function () {
    $build = FormBuild::factory()->built()->create(['manifest' => ['languages' => ['en']], 'mapping' => [['path' => '']]]);
    $other = FormBuild::factory()->built()->create();
    $recorded = fn (FormBuild $of): array => (array) DB::table('odk_form_builds')->where('id', $of->id)->first(['form_id', 'number', 'central_version', 'input_hash', 'mapping_hash', 'manifest', 'mapping']);
    $before = [$recorded($build), (array) DB::table('odk_form_builds')->where('id', $other->id)->first()];

    app(BuildProgress::class)->reach($build, BuildStep::SchemaRead, ['key' => 'value']);
    app(BuildProgress::class)->recordSchema($build, []);
    app(BuildProgress::class)->recordDeployed($build);

    expect([$recorded($build), (array) DB::table('odk_form_builds')->where('id', $other->id)->first()])->toBe($before)
        // The model in hand still holds its payload, and can be saved without tripping the immutability guard.
        ->and($build->manifest)->toBe(['languages' => ['en']])
        ->and($build->isDirty())->toBeFalse();
});

it('orders the steps of a build', function () {
    expect(BuildStep::Built->isBefore(BuildStep::Uploaded))->toBeTrue()
        ->and(BuildStep::AccessGranted->isBefore(BuildStep::DraftRestored))->toBeTrue()
        ->and(BuildStep::DraftRestored->isBefore(BuildStep::DraftRestored))->toBeFalse()
        ->and(BuildStep::Published->isBefore(BuildStep::SchemaRead))->toBeFalse();
});

<?php

use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Exceptions\BuildIsImmutable;
use Stats4sd\OdkLink\Core\Models\FormBuild;

it('refuses to change what a build recorded', function (string $attribute, mixed $newValue) {
    $build = FormBuild::factory()->create(['manifest' => ['languages' => ['en']], 'mapping' => [['path' => '']]]);
    $stored = $build->fresh()->getRawOriginal($attribute);

    $build->{$attribute} = $newValue;

    expect(fn () => $build->save())->toThrow(BuildIsImmutable::class, $attribute)
        ->and($build->fresh()->getRawOriginal($attribute))->toBe($stored);
})->with([
    'form_id' => ['form_id', 999_999],
    'number' => ['number', 42],
    'central_version' => ['central_version', 'v-rewritten'],
    'template_revision_id' => ['template_revision_id', 999_999],
    'input_hash' => ['input_hash', str_repeat('a', 64)],
    'mapping_hash' => ['mapping_hash', str_repeat('b', 64)],
    'manifest' => ['manifest', ['languages' => ['fr']]],
    'mapping' => ['mapping', [['path' => '/household/members']]],
]);

it('lets the deployment progress of a build move on', function () {
    $build = FormBuild::factory()->built()->create();

    $build->forceFill([
        'step' => BuildStep::Uploaded,
        'progress' => ['attachments' => [['name' => 'villages.csv', 'uploaded_at' => '2026-12-21T09:00:00Z']]],
        'schema' => [['path' => '/household', 'type' => 'structure']],
        'deployed_at' => now(),
    ])->save();

    expect($build->fresh())
        ->step->toBe(BuildStep::Uploaded)
        ->progress->toBe(['attachments' => [['name' => 'villages.csv', 'uploaded_at' => '2026-12-21T09:00:00Z']]])
        ->deployed_at->not->toBeNull();
});

it('leaves the payload columns out of a list query', function () {
    $build = FormBuild::factory()->create(['manifest' => ['languages' => ['en']]]);

    $listed = FormBuild::query()->withoutPayload()->findOrFail($build->getKey());

    expect(array_keys($listed->getAttributes()))
        ->toEqualCanonicalizing(array_values(array_diff(Schema::getColumnListing('odk_form_builds'), FormBuild::PAYLOAD_COLUMNS)))
        ->and($listed->central_version)->toBe($build->central_version);
});

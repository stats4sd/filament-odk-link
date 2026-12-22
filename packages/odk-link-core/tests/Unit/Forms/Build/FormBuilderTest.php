<?php

/*
 * C6 design, section 3.1: `FormBuilder::snapshot()` records what a form is now as a build, or finds the
 * build that already has these inputs.
 *
 * - L67: an unchanged form builds nothing new. M1, L90: a mapping-only change is a new build, and each
 *   build keeps the mapping it was made with.
 * - L61: a module the template gained is in the next build. L36, L02: a blocking problem refuses the
 *   build, names what is missing and writes nothing.
 * - L31: the mark is consumed in the snapshot's transaction and handed back for the run to restore.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Exceptions\BuildIsImmutable;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Forms\Build\BuildProgress;
use Stats4sd\OdkLink\Core\Forms\Build\FormBuilder;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\User;

beforeEach(fn () => prepareImports());

/** Makes the build the form's draft, as the last write of a deploy will. */
function pointDraftAt(Form $form, FormBuild $build): void
{
    app(BuildProgress::class)->recordDeployed($build);
    DB::table('odk_forms')->where('id', $form->id)->update(['draft_build_id' => $build->id]);
}

/** Makes the build what is live, as a publish will. */
function pointPublishedAt(Form $form, FormBuild $build): void
{
    pointDraftAt($form, $build);
    app(BuildProgress::class)->recordPublished($build);
    DB::table('odk_forms')->where('id', $form->id)->update(['published_build_id' => $build->id]);
}

describe('a new build', function () {
    it('records the form with its number, version, revision, requester, hashes, manifest and mapping', function () {
        $this->travelTo('2026-12-22 10:15:02');
        [$form, $template] = buildableForm();
        $user = User::create(['name' => 'Deployer']);

        $snapshot = snapshotOf($form, $user->id);
        $build = $snapshot->build;

        expect($snapshot->reused)->toBeFalse()
            ->and($build->exists)->toBeTrue()
            ->and($build->only(['form_id', 'number', 'central_version', 'template_revision_id', 'requested_by', 'input_hash', 'mapping_hash']))->toBe([
                'form_id' => $form->id,
                'number' => 1,
                'central_version' => '20261222101502.1',
                'template_revision_id' => $template->refresh()->current_revision_id,
                'requested_by' => $user->id,
                'input_hash' => $snapshot->inputs->inputHash,
                'mapping_hash' => $snapshot->inputs->mappingHash,
            ])
            ->and($build->step)->toBe(BuildStep::Built)
            ->and($build->progress)->toBe([])
            ->and([$build->schema, $build->deployed_at, $build->published_at])->toBe([null, null, null])
            ->and($build->manifest['form']['id'])->toBe($form->id)
            ->and(array_column($build->mapping, 'path'))->toBe(['', '/crop_rep', '/crop_rep/plot_rep', '/asset_rep'])
            ->and($snapshot->validation->passes())->toBeTrue()
            // The pointers are the deploy's to move, not the snapshot's.
            ->and($form->refresh()->only(['draft_build_id', 'published_build_id']))->toBe(['draft_build_id' => null, 'published_build_id' => null]);
    });

    it('writes the version in UTC, whatever the application\'s time zone', function () {
        config()->set('app.timezone', 'Africa/Nairobi');
        date_default_timezone_set('Africa/Nairobi');
        $this->travelTo('2026-12-22 02:00:00');
        [$form] = buildableForm();

        try {
            expect(snapshotOf($form)->build->central_version)->toBe('20261221230000.1');
        } finally {
            date_default_timezone_set('UTC');
        }
    });

    it('numbers the builds of a form from one, each form on its own', function () {
        [$form, $template] = buildableForm();
        $other = formOf($template);

        $first = snapshotOf($form)->build;
        $form->forceFill(['title' => 'Second title'])->save();
        $this->travel(1)->seconds();
        $second = snapshotOf($form)->build;

        expect([$first->number, $second->number, snapshotOf($other)->build->number])->toBe([1, 2, 1])
            ->and($second->central_version)->not->toBe($first->central_version)
            ->and(strlen($second->central_version))->toBeLessThanOrEqual(25);
    });

    it('refuses any later change to what the build recorded', function () {
        [$form] = buildableForm();
        $build = snapshotOf($form)->build;

        $build->manifest = [...$build->manifest, 'default_language' => 'fr'];

        expect(fn () => $build->save())->toThrow(BuildIsImmutable::class, 'manifest');
    });

    it('makes no request and reads no file', function () {
        [$form] = buildableForm();
        $disk = Storage::disk('local');
        $files = $disk->allFiles();

        foreach ($files as $file) {
            // A file that is gone cannot be read: the snapshot must not need any.
            $disk->move($file, "moved/{$file}");
        }

        $snapshot = snapshotOf($form);

        Http::assertNothingSent();
        expect($files)->not->toBe([])
            ->and($snapshot->build->getMedia('*'))->toHaveCount(0)
            ->and(array_column($snapshot->inputs->attachments, 'name'))->toBe(['farms.csv', 'logo.png', 'villages.csv']);
    });
});

describe('reuse', function () {
    it('reuses the draft build when nothing changed', function () {
        [$form] = buildableForm();
        $first = snapshotOf($form)->build;
        pointDraftAt($form, $first);

        $this->travel(2)->days();
        $again = snapshotOf($form);

        expect($again->reused)->toBeTrue()
            ->and($again->build->id)->toBe($first->id)
            ->and($again->build->manifest)->toBe($first->fresh()->manifest)
            ->and(FormBuild::query()->count())->toBe(1);
    });

    it('reuses the pending build of a run that never deployed it', function () {
        [$form] = buildableForm();
        $pending = snapshotOf($form)->build;

        $again = snapshotOf($form);

        expect($again->reused)->toBeTrue()
            ->and($again->build->id)->toBe($pending->id)
            ->and(FormBuild::query()->count())->toBe(1);
    });

    it('reuses the published build when the form is put back to what is live', function () {
        [$form] = buildableForm();
        $title = $form->title;
        $published = snapshotOf($form)->build;
        pointPublishedAt($form, $published);

        $form->forceFill(['title' => 'Edited'])->save();
        $this->travel(1)->seconds();
        $edited = snapshotOf($form)->build;
        pointDraftAt($form, $edited);

        $form->forceFill(['title' => $title])->save();
        $back = snapshotOf($form);

        expect($edited->id)->not->toBe($published->id)
            ->and($back->reused)->toBeTrue()
            ->and($back->build->id)->toBe($published->id)
            ->and(FormBuild::query()->count())->toBe(2);
    });

    it('never reuses an older build that is neither the draft, the pending nor the published one', function () {
        [$form] = buildableForm();
        $title = $form->title;
        $old = snapshotOf($form)->build;
        pointDraftAt($form, $old);

        $form->forceFill(['title' => 'Edited'])->save();
        $this->travel(1)->seconds();
        $edited = snapshotOf($form)->build;
        pointDraftAt($form, $edited);

        $form->forceFill(['title' => $title])->save();
        $this->travel(1)->seconds();
        $back = snapshotOf($form);

        expect($back->reused)->toBeFalse()
            ->and($back->build->number)->toBe(3)
            ->and($back->build->input_hash)->toBe($old->input_hash)
            ->and($back->build->central_version)->not->toBe($old->central_version);
    });

    it('leaves a pending build that no longer matches as history', function () {
        [$form] = buildableForm();
        $pending = snapshotOf($form)->build;

        $form->forceFill(['title' => 'Edited'])->save();
        $this->travel(1)->seconds();
        $next = snapshotOf($form);

        expect($next->reused)->toBeFalse()
            ->and($next->build->number)->toBe(2)
            ->and($pending->fresh())->not->toBeNull()
            ->and($pending->fresh()->deployed_at)->toBeNull();
    });
});

describe('the mapping', function () {
    it('makes a new build for a mapping-only change', function () {
        [$form, $template] = buildableForm();
        $first = snapshotOf($form)->build;
        pointDraftAt($form, $first);

        app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', DataTable::factory()->create());
        $this->travel(1)->seconds();
        $second = snapshotOf($form);

        expect($second->reused)->toBeFalse()
            ->and($second->build->input_hash)->toBe($first->input_hash)
            ->and($second->build->mapping_hash)->not->toBe($first->mapping_hash)
            ->and($second->build->central_version)->not->toBe($first->central_version)
            ->and($second->consumedStale['reason'])->toBe(MarkFormsStale::DATA_MAPPING);
    });

    it('freezes the mapping in the build', function () {
        [$form, $template] = buildableForm();
        $first = snapshotOf($form)->build;
        pointDraftAt($form, $first);
        $frozen = $first->fresh()->mapping;
        $table = DataTable::factory()->create();

        app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', $table);
        $this->travel(1)->seconds();
        $second = snapshotOf($form)->build;

        $assets = collect($second->mapping)->firstWhere('path', '/asset_rep');

        expect($first->fresh()->mapping)->toBe($frozen)
            ->and(collect($frozen)->firstWhere('path', '/asset_rep')['data_table_id'])->not->toBe($table->id)
            ->and($assets['data_table_id'])->toBe($table->id)
            ->and($assets['data_table_name'])->toBe($table->name)
            // The variables the template's new table lacked were made by this build, and are in its mapping.
            ->and(array_column($assets['variables'], 'name'))->toBe(['asset_name', 'asset_count'])
            ->and(array_filter(array_column($assets['variables'], 'variable_id')))->toHaveCount(2);
    });
});

it('includes a module the template gained since the last build', function () {
    [$form, $template] = buildableForm();
    $first = snapshotOf($form);
    pointDraftAt($form, $first->build);

    importWorkbook($template, workbookPath('template-v2.xlsx'));
    $this->travel(1)->seconds();
    $second = snapshotOf($form);

    expect(array_column($first->build->manifest['modules'], 'key'))->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and($second->reused)->toBeFalse()
        ->and(array_column($second->build->manifest['modules'], 'key'))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(array_column($second->build->manifest['rows'], 'name'))->toContain('owns_livestock', 'livestock_count')
        ->and($second->consumedStale['reason'])->toBe(MarkFormsStale::TEMPLATE_IMPORT);
});

describe('a refused build', function () {
    it('refuses a form with a blocking problem and writes nothing', function () {
        $this->travelTo('2026-03-01 09:00:00');
        [$form, $template] = buildableForm();
        formOf($template);
        // A variable the build would make, and a reference to a question the form does not have.
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'location')->id)->update(['relevant' => '${no_such_question} = 1']);
        DB::table('odk_variables')->where('name', 'area')->delete();
        app(MarkFormsStale::class)->forForms([$form->id], MarkFormsStale::OWNER_TEXT);
        $before = [contentSnapshot(), DB::table('odk_form_builds')->count(), DB::table('media')->count()];

        try {
            snapshotOf($form);
            $this->fail('The build was not refused.');
        } catch (BuildRefused $refused) {
        }

        $failure = OperationFailure::fromThrowable($refused);

        expect($refused->reason())->toBe('form_invalid')
            ->and($refused->validation()->codes())->toBe(['unknown_reference'])
            ->and($refused->getMessage())->toBe('The form has 1 problem(s) that must be fixed before it can be sent to ODK Central.')
            ->and([$failure->code, $failure->params, $failure->global])->toBe(['form_invalid', ['count' => 1], false])
            ->and([contentSnapshot(), DB::table('odk_form_builds')->count(), DB::table('media')->count()])->toBe($before)
            ->and($form->refresh()->stale_reason)->toBe(MarkFormsStale::OWNER_TEXT)
            ->and($form->stale_since->toDateTimeString())->toBe('2026-03-01 09:00:00');
    });

    it('names the list, the choices and the languages of a missing choice label', function () {
        [$form, $template] = buildableForm();
        $choice = baseChoice($template, 'crop_use', resolvedChoices($form, 'crop_use')[0]);
        DB::table('odk_texts')->where('item_type', 'odk_choice')->where('item_id', $choice->id)->whereIn('language_id', [languageId('fr'), languageId('fr-SN')])->delete();

        $refused = null;

        try {
            snapshotOf($form);
        } catch (BuildRefused $exception) {
            $refused = $exception;
        }

        $problems = $refused?->validation()->of(ProblemCode::LabelMissing);

        expect($problems)->toHaveCount(1)
            ->and($problems[0]->params)->toBe(['item' => "crop_use/{$choice->name}", 'list' => 'crop_use', 'languages' => ['fr', 'fr-SN']])
            ->and($problems[0]->message())->toBe("\"crop_use/{$choice->name}\" has no label in: fr, fr-SN.")
            ->and(FormBuild::query()->count())->toBe(0);
    });

    it('refuses for a problem of an attachment, with the validator\'s own problems beside it', function () {
        [$form, $template] = buildableForm();
        templateAttachment($template, 'farms.csv')->forceFill(['source' => 'entity_list', 'entity_list_name' => 'farms'])->save();
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'location')->id)->update(['relevant' => '${no_such_question} = 1']);

        expect(fn () => snapshotOf($form))->toThrow(function (BuildRefused $refused) {
            expect($refused->validation()->codes())->toBe(['unknown_reference', 'attachment_source_unavailable'])
                ->and($refused->params)->toBe(['count' => 2]);
        });
    });
});

describe('the stale mark', function () {
    it('takes the form\'s mark with the build and hands it back for a failed run to restore', function () {
        $this->travelTo('2026-03-01 09:00:00');
        [$form, $template] = buildableForm();
        $other = formOf($template);
        app(MarkFormsStale::class)->forTemplate($template, MarkFormsStale::MODULE_SETTINGS);

        $this->travelTo('2026-03-02 12:00:00');
        $snapshot = snapshotOf($form);

        expect($snapshot->consumedStale)->toBe(['since' => '2026-03-01 09:00:00', 'reason' => 'module_settings'])
            ->and($form->refresh()->only(['stale_since', 'stale_reason']))->toBe(['stale_since' => null, 'stale_reason' => null])
            ->and($other->refresh()->stale_reason)->toBe('module_settings')
            ->and(snapshotOf($form)->consumedStale)->toBeNull();
    });

    it('builds a form that has no mark, because it compares inputs and not the mark', function () {
        [$form] = buildableForm();
        pointDraftAt($form, snapshotOf($form)->build);
        DB::table('odk_forms')->where('id', $form->id)->update(['title' => 'Changed without a mark']);

        $snapshot = snapshotOf($form);

        expect($snapshot->reused)->toBeFalse()
            ->and($snapshot->consumedStale)->toBeNull();
    });
});

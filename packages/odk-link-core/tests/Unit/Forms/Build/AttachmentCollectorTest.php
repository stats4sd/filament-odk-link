<?php

/*
 * C6 design, section 4.1: a build carries the files its own rows refer to, and no other.
 *
 * - L68, F26 (c): a module left out of a form takes its files with it; an owner's module brings the
 *   template's files it refers to.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Forms\Build\AttachmentCollector;
use Stats4sd\OdkLink\Core\Forms\Build\AttachmentDelivery;
use Stats4sd\OdkLink\Core\Forms\Build\BuildAttachment;
use Stats4sd\OdkLink\Core\Forms\Build\EntityListAttachments;
use Stats4sd\OdkLink\Core\Forms\Build\UnavailableEntityListAttachments;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedAttachment;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

beforeEach(fn () => prepareImports());

/** @return array{0: list<BuildAttachment>, 1: list<string>} The attachments, and the codes of what stops one. */
function collectedFor(Form $form): array
{
    [$attachments, $problems] = app(AttachmentCollector::class)->collect(resolveForm($form));

    return [$attachments, array_map(fn ($problem): string => $problem->code->value, $problems)];
}

it('collects only attachments a row of the form refers to', function () {
    [$form, $template] = buildableForm();
    // A file the template defines and no row of this form uses.
    TemplateAttachment::factory()->create(['template_id' => $template->id, 'name' => 'unused.csv']);
    supplyFile($template, 'unused.csv');

    [$attachments, $problems] = collectedFor($form);
    $logo = collect($attachments)->firstWhere('name', 'logo.png');
    $media = templateAttachment($template, 'logo.png')->getFirstMedia(TemplateAttachment::FILE_COLLECTION);

    expect(array_column($attachments, 'name'))->toBe(['farms.csv', 'logo.png', 'villages.csv'])
        ->and($problems)->toBe([])
        ->and([$logo->source, $logo->delivery, $logo->mediaId, $logo->contents])->toBe([AttachmentSource::File, AttachmentDelivery::Upload, $media->id, null])
        ->and([$logo->sha256, $logo->md5, $logo->bytes])->toBe([hash('sha256', 'bytes of logo.png'), md5('bytes of logo.png'), strlen('bytes of logo.png')]);
});

it('includes the files an owner\'s module refers to', function () {
    [$form, $template] = buildableForm();
    DB::table('odk_form_modules')->where('form_id', $form->id)->where('module_id', baseModule($template, 'livelihoods')->id)->update(['included' => false]);
    $module = app(CreateOwnerModule::class)->handle(asSystem(), $form, 'team_extra', 'Team questions');
    $variant = ModuleVariant::query()->where('module_id', $module->id)->sole();

    expect(array_column(collectedFor($form)[0], 'name'))->toBe(['farms.csv', 'villages.csv']);

    app(AddOwnerQuestion::class)->handle(asSystem(), $form, $variant, new ModuleRow('team_note', 'note', texts: [
        'label' => ['en' => 'Our note', 'fr' => 'Notre note', 'fr-SN' => 'Notre note'],
        'image' => ['en' => 'logo.png'],
    ]));

    expect(array_column(collectedFor($form)[0], 'name'))->toBe(['farms.csv', 'logo.png', 'villages.csv'])
        ->and(collectedFor($form)[1])->toBe([]);
});

it('drops the files of a module left out', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);

    DB::table('odk_form_modules')->where('form_id', $form->id)->where('module_id', baseModule($template, 'livelihoods')->id)->update(['included' => false]);

    expect(array_column(collectedFor($form)[0], 'name'))->toBe(['farms.csv', 'villages.csv'])
        ->and(array_column(buildInputsOf($form)->manifest['attachments'], 'name'))->toBe(['farms.csv', 'villages.csv'])
        ->and(array_column(collectedFor($other)[0], 'name'))->toBe(['farms.csv', 'logo.png', 'villages.csv']);
});

it('passes over an unlinked file, which validation reports as missing', function () {
    $template = importedTemplate();
    supplyFile($template, 'logo.png');
    $form = formOf($template);

    [$attachments, $problems] = collectedFor($form);

    expect(array_column($attachments, 'name'))->toBe(['logo.png'])
        ->and($problems)->toBe([])
        ->and(array_column(array_map(fn ($problem) => $problem->params, validateForm($form)->of(ProblemCode::AttachmentMissing)), 'name'))->toBe(['villages.csv', 'farms.csv']);
});

it('reports a file stored without its digests as missing, and never reads the file to find them', function () {
    [$form, $template] = buildableForm();
    $farms = templateAttachment($template, 'farms.csv');
    // Stored beside the action: no SHA-256 and no MD5 on the media row.
    StoredFiles::store($farms, TemplateAttachment::FILE_COLLECTION, 'farms.csv');

    [$attachments, $problems] = app(AttachmentCollector::class)->collect(resolveForm($form));

    expect(array_column($attachments, 'name'))->toBe(['logo.png', 'villages.csv'])
        ->and($problems)->toHaveCount(1)
        ->and($problems[0]->toArray())->toBe(['code' => 'attachment_missing', 'blocking' => true, 'params' => ['name' => 'farms.csv', 'questions' => ['farm']]]);
});

it('refuses a file that comes from an entity list until entity lists are delivered', function () {
    [$form, $template] = buildableForm();
    templateAttachment($template, 'farms.csv')->forceFill(['source' => AttachmentSource::EntityList, 'entity_list_name' => 'farms'])->save();

    [$attachments, $problems] = app(AttachmentCollector::class)->collect(resolveForm($form));

    expect(app(EntityListAttachments::class))->toBeInstanceOf(UnavailableEntityListAttachments::class)
        ->and(array_column($attachments, 'name'))->toBe(['logo.png', 'villages.csv'])
        ->and($problems)->toHaveCount(1)
        ->and($problems[0]->toArray())->toBe(['code' => 'attachment_source_unavailable', 'blocking' => true, 'params' => ['name' => 'farms.csv', 'questions' => ['farm']]])
        ->and($problems[0]->message())->toBe('The file "farms.csv" (used by farm) comes from an entity list, which cannot be sent to ODK Central yet.');
});

it('carries what the entity list boundary supplies once it is bound', function () {
    [$form, $template] = buildableForm();
    templateAttachment($template, 'farms.csv')->forceFill(['source' => AttachmentSource::EntityList, 'entity_list_name' => 'farms'])->save();
    app()->bind(EntityListAttachments::class, fn () => new class implements EntityListAttachments
    {
        public function attachmentFor(FormDefinition $definition, ResolvedAttachment $attachment): BuildAttachment
        {
            return BuildAttachment::generated($attachment->name, AttachmentSource::EntityList, "name,label\nf1,Farm one\n");
        }
    });

    [$attachments, $problems] = collectedFor($form);

    expect($problems)->toBe([])
        ->and(collect($attachments)->firstWhere('name', 'farms.csv')->contents)->toBe("name,label\nf1,Farm one\n");
});

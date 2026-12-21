<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\OperationType;

/** Files on the package disk, one per owning model and collection, for the download and storage tests. */
class StoredFiles
{
    public const string BYTES = "PK\x03\x04 synthetic workbook \x00\x01\xff bytes";

    public static function store(HasMedia $model, string $collection, string $fileName = 'survey.xlsx', string $bytes = self::BYTES): Media
    {
        return $model->addMediaFromString($bytes)->usingFileName($fileName)->toMediaCollection($collection);
    }

    /**
     * One case per row of the download table: the ability the gate asks, and a closure that stores a file
     * for the given owner and returns the media with the subject the gate is asked about.
     *
     * @return array<string, array{0: Ability, 1: Closure(Model): array{0: Media, 1: Model}}>
     */
    public static function owningModels(): array
    {
        return [
            'a template revision workbook' => [Ability::TemplatesManage, function (Model $owner) {
                $template = Template::factory()->ownedBy($owner)->create();

                return [self::store(TemplateRevision::factory()->create(['template_id' => $template->getKey()]), TemplateRevision::WORKBOOK_COLLECTION), $template];
            }],
            'a template attachment file' => [Ability::TemplatesManage, function (Model $owner) {
                $template = Template::factory()->ownedBy($owner)->create();

                return [self::store(TemplateAttachment::factory()->create(['template_id' => $template->getKey()]), TemplateAttachment::FILE_COLLECTION, 'villages.csv'), $template];
            }],
            'a form build workbook' => [Ability::FormsDeploy, function (Model $owner) {
                $form = Form::factory()->ownedBy($owner)->create();

                return [self::store(FormBuild::factory()->create(['form_id' => $form->getKey()]), FormBuild::WORKBOOK_COLLECTION), $form];
            }],
            'a form build attachment' => [Ability::FormsDeploy, function (Model $owner) {
                $form = Form::factory()->ownedBy($owner)->create();

                return [self::store(FormBuild::factory()->create(['form_id' => $form->getKey()]), FormBuild::ATTACHMENTS_COLLECTION, 'villages.csv'), $form];
            }],
            'a submission attachment' => [Ability::SubmissionsView, function (Model $owner) {
                $form = Form::factory()->ownedBy($owner)->create();
                $submission = Submission::factory()->create(['form_id' => $form->getKey()]);

                return [self::store(SubmissionAttachment::factory()->create(['submission_id' => $submission->getKey()]), SubmissionAttachment::FILE_COLLECTION, 'photo.jpg'), $form];
            }],
            'an operation input' => [Ability::TextsManage, function (Model $owner) {
                $form = Form::factory()->ownedBy($owner)->create();

                return [self::store(Operation::factory()->forSubject($form, OperationType::TranslationImport)->create(), Operation::INPUT_COLLECTION, 'translations.xlsx'), $form];
            }],
        ];
    }
}

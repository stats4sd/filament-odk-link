<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a package file leaves the private disk: checked against the gate, then streamed as an
 * attachment. No URL to the file is ever generated.
 */
class DownloadFile
{
    /** The collections each owning model may serve. Media of any other model or collection is not found. */
    private const array COLLECTIONS = [
        TemplateRevision::class => [TemplateRevision::WORKBOOK_COLLECTION],
        TemplateAttachment::class => [TemplateAttachment::FILE_COLLECTION],
        FormBuild::class => [FormBuild::WORKBOOK_COLLECTION, FormBuild::ATTACHMENTS_COLLECTION],
        SubmissionAttachment::class => [SubmissionAttachment::FILE_COLLECTION],
        Operation::class => [Operation::INPUT_COLLECTION],
    ];

    public function __construct(private AccessGate $gate) {}

    /**
     * @throws ModelNotFoundException when the media is not a package file or its owning row is gone
     * @throws AccessDenied when the gate refuses the actor
     */
    public function handle(Actor $by, Media $media): StreamedResponse
    {
        [$ability, $subject] = $this->abilityAndSubject($media);

        $this->gate->authorize($by, $ability, Access::View, $subject);

        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        if (! $disk->exists($path)) {
            throw $this->notFound();
        }

        return $disk->download($path, $media->file_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The ability and subject of section 4.6 of the C2 design: the gate is asked about the template, the
     * form or the operation's subject, never about the file's own row.
     *
     * @return array{0: Ability, 1: Model}
     */
    private function abilityAndSubject(Media $media): array
    {
        $owningRow = $this->owningClass($media)::query()->find($media->model_id);

        [$ability, $subject] = match (true) {
            $owningRow instanceof TemplateRevision, $owningRow instanceof TemplateAttachment => [Ability::TemplatesManage, $owningRow->template],
            $owningRow instanceof FormBuild => [Ability::FormsDeploy, $owningRow->form],
            $owningRow instanceof SubmissionAttachment => [Ability::SubmissionsView, $owningRow->submission?->form],
            $owningRow instanceof Operation => [$owningRow->type->ability(), $owningRow->subject],
            default => throw $this->notFound(),
        };

        return [$ability, $subject ?? throw $this->notFound()];
    }

    /** @return class-string<Model> */
    private function owningClass(Media $media): string
    {
        foreach (self::COLLECTIONS as $class => $collections) {
            if ($media->model_type === MorphAliases::aliasFor($class) && in_array($media->collection_name, $collections, true)) {
                return $class;
            }
        }

        throw $this->notFound();
    }

    private function notFound(): ModelNotFoundException
    {
        return (new ModelNotFoundException)->setModel(Media::class);
    }
}

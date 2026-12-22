<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvRequest;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedAttachment;
use Stats4sd\OdkLink\Core\Forms\DefinitionProblem;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Turns the files a resolved form refers to into what a build sends. Only names a row or a media text of
 * this form uses are in the definition, so a module left out of a form takes its files with it.
 *
 * It reads no file and makes no request: a stored file's digests come from its media row, and a CSV is
 * generated in memory. An attachment the validator already reports as missing is passed over here.
 */
class AttachmentCollector
{
    public function __construct(
        private ChoiceListCsvProvider $provider,
        private DefaultChoiceListCsv $default,
        private ChoiceListCsvWriter $writer,
        private EntityListAttachments $entityLists,
    ) {}

    /** @return array{0: list<BuildAttachment>, 1: list<DefinitionProblem>} The attachments, sorted by name, and what stops one being supplied. */
    public function collect(FormDefinition $definition): array
    {
        $files = $this->storedFiles($definition);
        $attachments = [];
        $problems = [];

        foreach ($definition->attachments as $attachment) {
            $collected = match ($attachment->source) {
                AttachmentSource::File => $attachment->available ? ($files[$attachment->attachmentId] ?? $this->missing($attachment)) : null,
                AttachmentSource::ChoiceList => $attachment->available ? $this->choiceListCsv($definition, $attachment) : null,
                AttachmentSource::EntityList => $this->entityLists->attachmentFor($definition, $attachment)
                    ?? ProblemCode::AttachmentSourceUnavailable->problem(['name' => $attachment->name, 'questions' => $attachment->referencedBy]),
                null => null,
            };

            if ($collected instanceof BuildAttachment) {
                $attachments[] = $collected;
            }

            if ($collected instanceof DefinitionProblem) {
                $problems[] = $collected;
            }
        }

        usort($attachments, fn (BuildAttachment $a, BuildAttachment $b): int => strcmp($a->name, $b->name));

        return [$attachments, $problems];
    }

    /**
     * The stored file of each `file` attachment of the form, by attachment id, from one query. A file stored
     * without its digests (not through `SetAttachmentFile`) is absent.
     *
     * @return array<int, BuildAttachment>
     */
    private function storedFiles(FormDefinition $definition): array
    {
        $names = [];

        foreach ($definition->attachments as $attachment) {
            if ($attachment->source === AttachmentSource::File && $attachment->available && $attachment->attachmentId !== null) {
                $names[$attachment->attachmentId] = $attachment->name;
            }
        }

        if ($names === []) {
            return [];
        }

        $media = StoredMedia::query()
            ->where('model_type', MorphAliases::aliasFor(TemplateAttachment::class))
            ->whereIn('model_id', array_keys($names))
            ->where('collection_name', TemplateAttachment::FILE_COLLECTION)
            ->orderBy('id')
            ->get();

        $files = [];

        foreach ($media as $file) {
            $sha256 = $file->getCustomProperty('sha256');
            $md5 = $file->getCustomProperty('md5');

            if (! is_string($sha256) || ! is_string($md5)) {
                continue;
            }

            $files[(int) $file->model_id] = new BuildAttachment(
                name: $names[(int) $file->model_id],
                source: AttachmentSource::File,
                delivery: AttachmentDelivery::Upload,
                sha256: $sha256,
                md5: $md5,
                bytes: (int) $file->getCustomProperty('bytes', $file->size),
                mediaId: (int) $file->getKey(),
            );
        }

        return $files;
    }

    private function missing(ResolvedAttachment $attachment): DefinitionProblem
    {
        return ProblemCode::AttachmentMissing->problem(['name' => $attachment->name, 'questions' => $attachment->referencedBy]);
    }

    private function choiceListCsv(FormDefinition $definition, ResolvedAttachment $attachment): BuildAttachment | DefinitionProblem
    {
        $request = new ChoiceListCsvRequest(
            formId: $definition->formId,
            ownerId: $definition->ownerId,
            templateId: $definition->templateId,
            attachmentName: $attachment->name,
            list: $definition->lists[$attachment->listId],
            languages: $definition->languages,
            defaultLanguage: $definition->defaultLanguage,
        );

        $table = $this->provider->csvFor($request) ?? $this->default->csvFor($request);

        if (! $this->writer->accepts($table)) {
            return ProblemCode::ChoiceListCsvInvalid->problem(['name' => $attachment->name]);
        }

        return BuildAttachment::generated($attachment->name, AttachmentSource::ChoiceList, $this->writer->bytes($table), $request->list->listName);
    }
}

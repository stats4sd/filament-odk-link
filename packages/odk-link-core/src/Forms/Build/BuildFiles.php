<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * The files of a build on the private disk: its workbook, and a copy of each file it sends. Every build has
 * its own copies, so a build is exact and self-contained and two builds never share a generated file.
 *
 * Called after the snapshot's transaction has committed, never inside one: the disk may be remote. A file
 * that is already stored is left alone, so a run that finds a build whose worker died before its files were
 * stored completes them, and the same inputs give the same bytes.
 */
class BuildFiles
{
    /** The custom property that holds an attachment's own name: the stored file name is a cleaned copy. */
    public const string NAME_PROPERTY = 'attachment';

    public function __construct(private XlsformWriter $writer) {}

    /**
     * Stores the workbook and each uploaded attachment as private media of the build. Stores nothing twice.
     *
     * @throws BuildRefused `build_inputs_changed` when a template's file was replaced since the snapshot
     */
    public function store(FormBuild $build, BuildInputs $inputs): void
    {
        $this->storeWorkbook($build);

        $stored = [];

        foreach ($this->media($build, FormBuild::ATTACHMENTS_COLLECTION) as $media) {
            $stored[(string) $media->getCustomProperty(self::NAME_PROPERTY, $media->file_name)] = $media;
        }

        foreach ($inputs->attachments as $attachment) {
            if ($attachment->delivery !== AttachmentDelivery::Upload) {
                continue;
            }

            $existing = $stored[$attachment->name] ?? null;

            if ($existing !== null && $existing->getCustomProperty('sha256') === $attachment->sha256) {
                continue;
            }

            $existing?->delete();
            $this->storeAttachment($build, $attachment);
        }
    }

    /**
     * A local copy of the stored workbook, or of the attachment of that name, for an upload. The caller
     * removes it.
     *
     * @throws ModelNotFoundException when the build has no such file stored
     */
    public function localCopy(FormBuild $build, ?string $attachment = null): string
    {
        return $this->copyToTemporaryFile($this->find($build, $attachment) ?? throw (new ModelNotFoundException)->setModel(Media::class));
    }

    /** The stored workbook of a build, or its attachment of that name. */
    public function find(FormBuild $build, ?string $attachment = null): ?Media
    {
        if ($attachment === null) {
            return $this->media($build, FormBuild::WORKBOOK_COLLECTION)[0] ?? null;
        }

        return array_find(
            $this->media($build, FormBuild::ATTACHMENTS_COLLECTION),
            fn (Media $media): bool => $media->getCustomProperty(self::NAME_PROPERTY, $media->file_name) === $attachment,
        );
    }

    /** @return list<Media> */
    private function media(FormBuild $build, string $collection): array
    {
        return array_values(StoredMedia::query()
            ->where('model_type', MorphAliases::aliasFor(FormBuild::class))
            ->where('model_id', $build->getKey())
            ->where('collection_name', $collection)
            ->orderBy('id')
            ->get()
            ->all());
    }

    /** Written from the build's own manifest and version, so the file is what the record says. */
    private function storeWorkbook(FormBuild $build): void
    {
        if ($this->media($build, FormBuild::WORKBOOK_COLLECTION) !== []) {
            return;
        }

        $path = self::temporaryFile();

        try {
            $this->writer->write($build->manifest, $build->central_version, $path);

            $name = "{$build->manifest['form']['central_form_id']}-{$build->number}";

            $build->addMedia($path)
                ->usingName($name)
                ->usingFileName("{$name}.xlsx")
                ->toMediaCollection(FormBuild::WORKBOOK_COLLECTION);
        } finally {
            self::remove($path);
        }
    }

    private function storeAttachment(FormBuild $build, BuildAttachment $attachment): void
    {
        $properties = [self::NAME_PROPERTY => $attachment->name, 'sha256' => $attachment->sha256, 'md5' => $attachment->md5];

        if ($attachment->contents !== null) {
            $build->addMediaFromString($attachment->contents)
                ->usingName($attachment->name)
                ->usingFileName($attachment->name)
                ->withCustomProperties($properties)
                ->toMediaCollection(FormBuild::ATTACHMENTS_COLLECTION);

            return;
        }

        $source = $attachment->mediaId === null ? null : StoredMedia::query()->find($attachment->mediaId);

        if ($source === null) {
            throw BuildRefused::inputsChanged($attachment->name);
        }

        $path = $this->copyToTemporaryFile($source);

        try {
            // The bytes that were copied, not the row's note of them: the file may have been replaced since the snapshot.
            if (hash_file('sha256', $path) !== $attachment->sha256) {
                throw BuildRefused::inputsChanged($attachment->name);
            }

            $build->addMedia($path)
                ->usingName($attachment->name)
                ->usingFileName($attachment->name)
                ->withCustomProperties($properties)
                ->toMediaCollection(FormBuild::ATTACHMENTS_COLLECTION);
        } finally {
            self::remove($path);
        }
    }

    private function copyToTemporaryFile(Media $media): string
    {
        $path = self::temporaryFile();
        $source = $media->stream();
        $target = fopen($path, 'wb');

        try {
            if (! is_resource($source) || $target === false || stream_copy_to_stream($source, $target) === false) {
                throw new RuntimeException('A stored file of a form build could not be read.');
            }
        } catch (RuntimeException $exception) {
            self::remove($path);

            throw $exception;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($target)) {
                fclose($target);
            }
        }

        return $path;
    }

    /** A file of this process alone: two builds never write to one path. */
    private static function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'odk-link-build-');

        if ($path === false) {
            throw new RuntimeException('No temporary file could be made for a form build.');
        }

        return $path;
    }

    private static function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

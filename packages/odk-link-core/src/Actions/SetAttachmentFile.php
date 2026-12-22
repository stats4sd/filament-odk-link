<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidAttachmentUpload;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Supplies the file of one attachment of a template: an image, a CSV, anything a question reads by name.
 * Forms built afterwards carry it; a build already made keeps the file it was made with.
 *
 * The file is stored under the attachment's own name with its SHA-256, MD5 and size, which a build reads
 * instead of the file. Every form of the template is marked as possibly out of date, not only the forms that
 * use the attachment: a form that does not use it builds what it built before. The same file again writes
 * and marks nothing.
 */
class SetAttachmentFile
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @param  string  $path  A readable local file. It is left where it is.
     * @param  string  $originalName  As the browser sent it: untrusted, kept only as a cleaned note.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws InvalidAttachmentUpload `unreadable` or `too_large`; nothing is stored
     */
    public function handle(Actor $by, TemplateAttachment $attachment, string $path, string $originalName): TemplateAttachment
    {
        $template = $attachment->template()->firstOrFail();

        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template);

        if (! is_file($path) || ! is_readable($path)) {
            throw InvalidAttachmentUpload::because(InvalidAttachmentUpload::UNREADABLE);
        }

        $bytes = (int) filesize($path);
        $maxKilobytes = (int) config('odk-link.attachments.max_file_kilobytes', 10240);

        if ($bytes > $maxKilobytes * 1024) {
            throw InvalidAttachmentUpload::because(InvalidAttachmentUpload::TOO_LARGE, ['max' => $maxKilobytes]);
        }

        $sha256 = (string) hash_file('sha256', $path);
        $attachment = TemplateAttachment::query()->findOrFail($attachment->getKey());
        $stored = $attachment->getFirstMedia(TemplateAttachment::FILE_COLLECTION);

        if ($attachment->source === AttachmentSource::File && $stored?->getCustomProperty('sha256') === $sha256) {
            return $attachment;
        }

        // Outside any transaction: on a remote disk this is an HTTP call. The collection holds one file, so
        // the one it replaces goes when this one is stored.
        $attachment->addMedia($path)
            ->preservingOriginal()
            ->usingName($attachment->name)
            ->usingFileName($attachment->name)
            ->withCustomProperties([
                'sha256' => $sha256,
                'md5' => (string) md5_file($path),
                'bytes' => $bytes,
                'original_name' => self::displayName($originalName),
            ])
            ->toMediaCollection(TemplateAttachment::FILE_COLLECTION);

        return $template->getConnection()->transaction(function () use ($template, $attachment): TemplateAttachment {
            $this->lock->exclusive($template);

            $attachment = TemplateAttachment::query()->findOrFail($attachment->getKey());
            $attachment->fill(['source' => AttachmentSource::File, 'choice_list_id' => null, 'entity_list_name' => null])->save();

            $this->stale->forTemplate($template, MarkFormsStale::ATTACHMENT);

            return $attachment;
        });
    }

    /** A plain file name: no directory, no control character, at most 255 characters. It never names the stored file. */
    private static function displayName(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', mb_scrub($originalName)));

        return trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name), 0, 255));
    }
}

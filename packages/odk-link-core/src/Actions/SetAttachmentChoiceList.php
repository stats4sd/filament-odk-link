<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Makes one attachment of a template a CSV written from a choice list of the same template. Each form gets
 * the list as that form has it: without the choices its owner hides, with the owner's own.
 *
 * A file stored for the attachment is removed once the change has committed. Every form of the template is
 * marked as possibly out of date. The same list again writes and marks nothing.
 */
class SetAttachmentChoiceList
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the list is not a live list of the template's own; nothing is changed
     */
    public function handle(Actor $by, TemplateAttachment $attachment, ChoiceList $list): TemplateAttachment
    {
        $template = $attachment->template()->firstOrFail();

        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template);

        return $template->getConnection()->transaction(function () use ($template, $attachment, $list): TemplateAttachment {
            $this->lock->exclusive($template);

            $attachment = TemplateAttachment::query()->findOrFail($attachment->getKey());
            $list = ChoiceList::query()->find($list->getKey());

            if ($list === null || (int) $list->template_id !== (int) $attachment->template_id || $list->owner_id !== null || $list->retired_at !== null) {
                throw OwnerMismatch::forgedOwner();
            }

            if ($attachment->source === AttachmentSource::ChoiceList && (int) $attachment->choice_list_id === (int) $list->getKey()) {
                return $attachment;
            }

            $attachment->fill(['source' => AttachmentSource::ChoiceList, 'choice_list_id' => $list->getKey(), 'entity_list_name' => null])->save();

            StoredMedia::remove(
                StoredMedia::query()
                    ->where('model_type', MorphAliases::aliasFor(TemplateAttachment::class))
                    ->where('model_id', $attachment->getKey())
                    ->where('collection_name', TemplateAttachment::FILE_COLLECTION),
                $template->getConnection(),
            );

            $this->stale->forTemplate($template, MarkFormsStale::ATTACHMENT);

            return $attachment;
        });
    }
}

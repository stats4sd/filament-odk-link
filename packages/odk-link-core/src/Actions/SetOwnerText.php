<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerTextWriter;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Sets one owner's wording of one text (a label, a hint, a message, a media file name) of a question or a
 * choice of its form, in one language. It takes precedence over the template's text in that language and
 * is seen by no other owner.
 *
 * `null` removes the owner's wording, so the template's is used again. An empty string is kept: it is the
 * owner's decision to show nothing. A required label left blank that way is reported when the form is
 * validated.
 *
 * Saving the text it already has writes nothing and does not mark the form. When only the template's source
 * text has changed since, the save records that the owner has seen the new source.
 */
class SetOwnerText
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerTextWriter $texts,
        private ModuleContentStore $store,
    ) {}

    /**
     * @return ?Text The owner's text as stored, null when it was removed or there was none.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the item is not part of this form's template, or is another owner's
     * @throws InvalidArgumentException for the row that closes a group or repeat, which has no text
     */
    public function handle(Actor $by, Form $form, SurveyRow | Choice $item, TextField $field, Language $language, ?string $text): ?Text
    {
        $this->gate->authorize($by, Ability::TextsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::OWNER_TEXT, function (OwnerChange $change) use ($item, $field, $language, $text): ?Text {
            $item = $item instanceof SurveyRow ? $change->row($item) : $change->choice($item);

            if ($item instanceof SurveyRow && $item->isClosing()) {
                throw new InvalidArgumentException('The row that closes a group or repeat has no text.');
            }

            if ($this->texts->set($change, $item, $field, (int) $language->getKey(), $text)) {
                $change->made();

                // The owner's wording is part of the content of the owner's own variant.
                if ($item instanceof SurveyRow && $item->variant !== null && ($item->variant->owner_id ?? $item->variant->module?->owner_id) !== null) {
                    $this->store->rehash($item->variant);
                }
            }

            return Text::query()
                ->where('item_type', MorphAliases::aliasFor($item::class))
                ->where('item_id', $item->getKey())
                ->where('field', $field->value)
                ->where('language_id', $language->getKey())
                ->where('owner_id', $change->ownerId())
                ->first();
        });
    }
}

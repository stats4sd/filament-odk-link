<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;

/** The rules the owner choice actions share. Used inside an owner change. */
class OwnerChoices
{
    /**
     * A name is 1 to 255 characters with no white space, as ODK needs for a select_multiple value. It is
     * free when neither the owner nor the live template has a choice of that name and filter in the list:
     * a template choice the owner hides still holds its name, so a hide can be undone.
     *
     * @throws OwnerContentRefused `choice_name_invalid` or `choice_name_taken`
     */
    public function assertNameFree(OwnerChange $change, ChoiceList $list, string $name, string $filterKey, ?Choice $except = null): void
    {
        if ($name === '' || mb_strlen($name) > 255 || preg_match('/\s/u', $name) === 1 || mb_strlen($filterKey) > 255) {
            throw OwnerContentRefused::because(OwnerContentRefused::CHOICE_NAME_INVALID);
        }

        $taken = Choice::query()
            ->where('choice_list_id', $list->getKey())
            ->where('name', $name)
            ->where('filter_key', $filterKey)
            ->where(fn ($query) => $query
                ->where('owner_id', $change->ownerId())
                ->orWhere(fn ($template) => $template->whereNull('owner_id')->whereNull('retired_at')))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->exists();

        if ($taken) {
            throw OwnerContentRefused::because(OwnerContentRefused::CHOICE_NAME_TAKEN, ['name' => $name]);
        }
    }

    /**
     * The owner's own choice, read under the lock.
     *
     * @throws OwnerContentRefused `not_owner_choice` for a choice of the template
     */
    public function own(OwnerChange $change, Choice $choice): Choice
    {
        $choice = $change->choice($choice);

        if (! $change->owns($choice->owner_id)) {
            throw OwnerContentRefused::because(OwnerContentRefused::NOT_OWNER_CHOICE);
        }

        return $choice;
    }

    /**
     * A live choice of the template, read under the lock.
     *
     * @throws OwnerContentRefused `not_template_choice` for an owner's choice or one that has left the template
     */
    public function ofTemplate(OwnerChange $change, Choice $choice): Choice
    {
        $choice = $change->choice($choice);

        if ($choice->owner_id !== null || $choice->choiceList->owner_id !== null || $choice->retired_at !== null) {
            throw OwnerContentRefused::because(OwnerContentRefused::NOT_TEMPLATE_CHOICE);
        }

        return $choice;
    }

    /**
     * @param  array<string, string>  $extra  Header => value.
     * @return list<array{header: string, value: string}> As a template choice stores its other columns.
     */
    public static function extra(array $extra): array
    {
        $pairs = [];

        foreach ($extra as $header => $value) {
            if ((string) $value !== '') {
                $pairs[] = ['header' => (string) $header, 'value' => (string) $value];
            }
        }

        return $pairs;
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoiceList;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/** An owner's own choice lists under a template. Used inside an owner change. */
class OwnerLists
{
    public function __construct(private OwnerTextWriter $texts) {}

    /**
     * @throws OwnerContentRefused `list_name_invalid` or `list_name_taken`
     */
    public function create(OwnerChange $change, string $listName): ChoiceList
    {
        if (preg_match(OwnerModules::NAME_PATTERN, $listName) !== 1) {
            throw OwnerContentRefused::because(OwnerContentRefused::LIST_NAME_INVALID, ['list' => $listName]);
        }

        if ($this->visible($change, $listName) !== null) {
            throw OwnerContentRefused::because(OwnerContentRefused::LIST_NAME_TAKEN, ['list' => $listName]);
        }

        return ChoiceList::query()->create([
            'template_id' => $change->template->getKey(),
            'owner_id' => $change->ownerId(),
            'list_name' => $listName,
            'owners_may_add' => true,
            'owners_may_hide' => false,
        ]);
    }

    /**
     * Makes the owner's list from a workbook's, with its choices and labels, unless the template or the
     * owner already has a list of that name: then the list that exists stands and nothing is written.
     */
    public function createFromWorkbook(OwnerChange $change, ParsedChoiceList $parsed): bool
    {
        if ($this->visible($change, $parsed->listName) !== null) {
            return false;
        }

        $list = $this->create($change, $parsed->listName);
        $list->update(['extra_fields' => $parsed->extraFields]);

        $languageIds = Language::query()->pluck('id', 'tag');

        foreach ($parsed->choices as $parsedChoice) {
            $choice = Choice::query()->create([
                'choice_list_id' => $list->getKey(),
                'owner_id' => $change->ownerId(),
                'name' => $parsedChoice->name,
                'filter_key' => $parsedChoice->filterKey,
                'position' => $parsedChoice->position,
                'extra' => $parsedChoice->extra,
            ]);

            foreach ($parsedChoice->texts as $text) {
                $this->texts->set($change, $choice, $text->field, (int) $languageIds[$text->languageTag], $text->text);
            }
        }

        return true;
    }

    /**
     * @throws OwnerContentRefused `not_owner_list` or `list_in_use`
     */
    public function delete(OwnerChange $change, ChoiceList $list): void
    {
        $list = $change->list($list);

        if (! $change->owns($list->owner_id)) {
            throw OwnerContentRefused::because(OwnerContentRefused::NOT_OWNER_LIST);
        }

        if (SurveyRow::query()->where('choice_list_id', $list->getKey())->exists()) {
            throw OwnerContentRefused::because(OwnerContentRefused::LIST_IN_USE);
        }

        $choiceIds = Choice::query()->where('choice_list_id', $list->getKey())->pluck('id');

        // No foreign key covers the polymorphic text, so it goes first and by name.
        Text::query()->where('item_type', MorphAliases::aliasFor(Choice::class))->whereIn('item_id', $choiceIds)->delete();
        Choice::query()->whereKey($choiceIds)->delete();
        $list->delete();
    }

    /** The live list of the template, or the owner's own, with this name. */
    private function visible(OwnerChange $change, string $listName): ?ChoiceList
    {
        return ChoiceList::query()
            ->where('template_id', $change->template->getKey())
            ->where('list_name', $listName)
            ->where(fn ($query) => $query->where('owner_id', $change->ownerId())->orWhere(fn ($query) => $query->whereNull('owner_id')->whereNull('retired_at')))
            ->first();
    }
}

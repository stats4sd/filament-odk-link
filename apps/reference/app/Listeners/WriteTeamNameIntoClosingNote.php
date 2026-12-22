<?php

namespace App\Listeners;

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\SetOwnerText;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Events\BuildingForm;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\SurveyRow;

/**
 * Shows the hook a host uses to bring what it manages for a team up to date just before that team's form is
 * built: the closing note of the form, when its template has one named `end_note`, names the team.
 *
 * `BuildingForm` is dispatched synchronously by the job of a deploy or a publish, outside any transaction and
 * before the form is read, so what is written here is in the build. It must not be queued, and an exception
 * thrown here fails that run with `building_form_hook_failed`.
 */
class WriteTeamNameIntoClosingNote
{
    public const string Question = 'end_note';

    public const string LanguageTag = 'en';

    public function __construct(private SetOwnerText $setOwnerText) {}

    public function handle(BuildingForm $event): void
    {
        $form = Form::query()->find($event->formId);
        $language = Language::query()->where('tag', self::LanguageTag)->first();
        $owner = Team::query()->find($event->ownerId);

        if ($form === null || $language === null || $owner === null) {
            return;
        }

        $note = SurveyRow::query()
            ->where('name', self::Question)
            ->whereHas('variant', fn ($variant) => $variant->whereNull('owner_id')->whereHas(
                'module',
                fn ($module) => $module->where('template_id', $event->templateId)->whereNull('owner_id'),
            ))
            ->first();

        if ($note === null) {
            return;
        }

        $this->setOwnerText->handle(Actor::system('reference host'), $form, $note, TextField::Label, $language, self::textFor($owner));
    }

    public static function textFor(FormOwner $owner): string
    {
        return "Thank you. This form belongs to {$owner->ownerName()}.";
    }
}

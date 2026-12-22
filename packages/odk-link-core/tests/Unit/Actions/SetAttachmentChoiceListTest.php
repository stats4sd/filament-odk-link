<?php

/* C6 design, section 4.2: making a template's attachment the CSV of one of its choice lists. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerChoiceList;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentChoiceList;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

beforeEach(fn () => prepareImports());

it('is guarded like every action', function () {
    $template = importedTemplate();
    $attachment = templateAttachment($template, 'villages.csv');
    $list = baseList($template, 'district');

    expectGuarded(fn (Actor $by) => app(SetAttachmentChoiceList::class)->handle($by, $attachment, $list), Ability::TemplatesManage, $template);
});

it('points the attachment at the list and removes the file it had', function () {
    $template = importedTemplate();
    $attachment = supplyFile($template, 'villages.csv', "name,label\nv,Village\n");
    $list = baseList($template, 'district');

    $attachment = app(SetAttachmentChoiceList::class)->handle(asSystem(), $attachment, $list);

    expect($attachment->only(['source', 'choice_list_id', 'entity_list_name']))->toBe(['source' => AttachmentSource::ChoiceList, 'choice_list_id' => $list->id, 'entity_list_name' => null])
        ->and(DB::table('media')->where('model_type', 'odk_template_attachment')->where('model_id', $attachment->id)->count())->toBe(0);
});

it('marks every form of the template, and no form of another', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);
    clearStale($other);
    [$elsewhere] = buildableForm('template-v2.xlsx');

    app(SetAttachmentChoiceList::class)->handle(asSystem(), templateAttachment($template, 'villages.csv'), baseList($template, 'region'));

    expect(staleReasons($form, $other, $elsewhere))->toBe([$form->id => MarkFormsStale::ATTACHMENT, $other->id => MarkFormsStale::ATTACHMENT, $elsewhere->id => null]);
});

it('writes and marks nothing for the same list again', function () {
    [$form, $template] = buildableForm();
    $before = DB::table('odk_template_attachments')->get()->all();

    $this->travel(1)->hours();
    app(SetAttachmentChoiceList::class)->handle(asSystem(), templateAttachment($template, 'villages.csv'), baseList($template, 'district'));

    expect(DB::table('odk_template_attachments')->get()->all())->toEqual($before)
        ->and(staleReasons($form))->toBe([$form->id => null]);
});

it('refuses a list that is not a live list of the template\'s own, and changes nothing', function (Closure $listFor) {
    [$form, $template] = buildableForm();
    $list = $listFor($form, $template);
    $before = [DB::table('odk_template_attachments')->get()->all(), DB::table('media')->count()];

    expect(fn () => app(SetAttachmentChoiceList::class)->handle(asSystem(), templateAttachment($template, 'logo.png'), $list))->toThrow(OwnerMismatch::class)
        ->and([DB::table('odk_template_attachments')->get()->all(), DB::table('media')->count()])->toEqual($before)
        ->and(staleReasons($form))->toBe([$form->id => null]);
})->with([
    'a list of another template' => [fn () => baseList(importedTemplate('template-v2.xlsx'), 'region')],
    'an owner\'s own list' => [fn ($form) => app(CreateOwnerChoiceList::class)->handle(asSystem(), $form, 'team_places')],
    'a retired list' => [fn ($form, $template) => tap(baseList($template, 'crop_use'))->forceFill(['retired_at' => now()])->save() ? ChoiceList::query()->where('template_id', $template->id)->where('list_name', 'crop_use')->sole() : null],
]);

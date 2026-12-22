<?php

/* C6 design, section 4.2: supplying the file of a template's attachment. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentFile;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Exceptions\InvalidAttachmentUpload;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

beforeEach(fn () => prepareImports());

it('is guarded like every action', function () {
    $template = importedTemplate();
    $attachment = templateAttachment($template, 'logo.png');

    expectGuarded(fn (Actor $by) => app(SetAttachmentFile::class)->handle($by, $attachment, fileWith('a picture'), 'logo.png'), Ability::TemplatesManage, $template);
});

it('stores the file privately under the attachment\'s name, with its digests and size', function () {
    $template = importedTemplate();
    $path = fileWith('a picture');

    $attachment = app(SetAttachmentFile::class)->handle(asSystem(), templateAttachment($template, 'logo.png'), $path, "C:\\Users\\me\\..\\My Logo\x07.PNG");
    $media = $attachment->getFirstMedia(TemplateAttachment::FILE_COLLECTION);

    expect($attachment->only(['source', 'choice_list_id', 'entity_list_name']))->toBe(['source' => AttachmentSource::File, 'choice_list_id' => null, 'entity_list_name' => null])
        ->and($media->file_name)->toBe('logo.png')
        ->and($media->disk)->toBe(config('odk-link.storage.disk'))
        ->and($media->custom_properties)->toEqual(['sha256' => hash('sha256', 'a picture'), 'md5' => md5('a picture'), 'bytes' => 9, 'original_name' => 'My Logo.PNG'])
        // The caller's file is left where it is.
        ->and(file_get_contents($path))->toBe('a picture');
});

it('replaces a list or an earlier file, and keeps one file only', function () {
    $template = importedTemplate();
    supplyAttachments($template, ['logo.png' => 'region']);

    $attachment = supplyFile($template, 'logo.png', 'first');
    $attachment = supplyFile($template, 'logo.png', 'second');

    expect($attachment->source)->toBe(AttachmentSource::File)
        ->and($attachment->choice_list_id)->toBeNull()
        ->and(DB::table('media')->where('model_type', 'odk_template_attachment')->where('model_id', $attachment->id)->count())->toBe(1)
        ->and($attachment->getFirstMedia(TemplateAttachment::FILE_COLLECTION)->getCustomProperty('sha256'))->toBe(hash('sha256', 'second'));
});

it('marks every form of the template, and no form of another', function () {
    $this->travelTo('2026-03-01 09:00:00');
    [$form, $template] = buildableForm();
    $other = formOf($template);
    clearStale($other);
    [$elsewhere] = buildableForm('template-v2.xlsx');

    supplyFile($template, 'logo.png', 'a newer picture');

    expect(staleReasons($form, $other, $elsewhere))->toBe([$form->id => MarkFormsStale::ATTACHMENT, $other->id => MarkFormsStale::ATTACHMENT, $elsewhere->id => null])
        ->and($form->refresh()->stale_since->toDateTimeString())->toBe('2026-03-01 09:00:00');
});

it('writes and marks nothing for the same file again', function () {
    [$form, $template] = buildableForm();
    $before = [DB::table('media')->get()->all(), DB::table('odk_template_attachments')->get()->all()];

    $this->travel(1)->hours();
    supplyFile($template, 'logo.png', 'bytes of logo.png');

    expect([DB::table('media')->get()->all(), DB::table('odk_template_attachments')->get()->all()])->toEqual($before)
        ->and(staleReasons($form))->toBe([$form->id => null]);
});

it('refuses a file that is too large or cannot be read, and stores nothing', function () {
    [$form, $template] = buildableForm();
    config()->set('odk-link.attachments.max_file_kilobytes', 1);
    $before = DB::table('media')->get()->all();
    $attachment = templateAttachment($template, 'logo.png');

    expect(fn () => app(SetAttachmentFile::class)->handle(asSystem(), $attachment, fileWith(str_repeat('x', 1025)), 'logo.png'))
        ->toThrow(InvalidAttachmentUpload::class, 'The file is larger than the 1 KB an attachment may be.')
        ->and(fn () => app(SetAttachmentFile::class)->handle(asSystem(), $attachment, sys_get_temp_dir() . '/odk-link-no-such-file', 'logo.png'))
        ->toThrow(fn (InvalidAttachmentUpload $refused) => expect($refused->reason())->toBe('unreadable'))
        ->and(DB::table('media')->get()->all())->toEqual($before)
        ->and(staleReasons($form))->toBe([$form->id => null]);

    app(SetAttachmentFile::class)->handle(asSystem(), $attachment, fileWith(str_repeat('x', 1024)), 'logo.png');

    expect($attachment->refresh()->getFirstMedia(TemplateAttachment::FILE_COLLECTION)->getCustomProperty('bytes'))->toBe(1024);
});

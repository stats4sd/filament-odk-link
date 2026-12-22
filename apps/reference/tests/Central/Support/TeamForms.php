<?php

namespace Tests\Central\Support;

use App\Models\Team;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Actions\PublishForm;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentChoiceList;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentFile;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;

/**
 * What the build, deploy and publish steps of the real-Central suite share: a template imported through the
 * package's own action (so ODK Central checks its workbook), a team's form of it, and a deploy or a publish
 * started as the system. The queue of the suite is synchronous, so the operation returned has finished.
 *
 * Nothing here talks to ODK Central itself: the package does.
 */
class TeamForms
{
    public static function actor(): Actor
    {
        return Actor::system('central suite');
    }

    /** A private disk for the package's files, and the languages the core's template workbook is written in. */
    public static function prepare(): void
    {
        Storage::fake(config('odk-link.storage.disk'));
        Artisan::call('odk-link:install-languages');
        Language::query()->firstOrCreate(['tag' => 'fr-SN'], ['name' => 'French (Senegal)']);
    }

    /**
     * The core's synthetic template (`template-v1.xlsx`), imported, with every file it names supplied:
     * `villages.csv` from the list `district`, `logo.png` and `farms.csv` as files.
     */
    public static function householdTemplate(string $title = 'Household survey'): Template
    {
        $fixtures = base_path('vendor/stats4sd/odk-link-core/tests/fixtures/workbooks');
        $template = self::import($title, "{$fixtures}/template-v1.xlsx");

        // Teams may add to and hide from the list of districts: that is how a test changes a form.
        app(SetChoiceListSettings::class)->handle(self::actor(), self::district($template), true, true);

        foreach (TemplateAttachment::query()->where('template_id', $template->id)->orderBy('id')->get() as $attachment) {
            match ($attachment->name) {
                'villages.csv' => app(SetAttachmentChoiceList::class)->handle(self::actor(), $attachment, self::district($template)),
                'logo.png' => app(SetAttachmentFile::class)->handle(self::actor(), $attachment, "{$fixtures}/attachments/logo.png", 'logo.png'),
                default => app(SetAttachmentFile::class)->handle(self::actor(), $attachment, self::csv("name,label\nfarm_1,Synthetic farm\n"), $attachment->name),
            };
        }

        return $template->refresh();
    }

    /** The template's own list of districts, which `villages.csv` is written from. */
    public static function district(Template $template): ChoiceList
    {
        return ChoiceList::query()->where('template_id', $template->id)->whereNull('owner_id')->where('list_name', 'district')->sole();
    }

    /**
     * A change of the team's own to its form: one district hidden. The workbook changes, and so does the
     * CSV written from that list; no other file does.
     */
    public static function hideADistrict(Form $form): void
    {
        $district = Choice::query()
            ->where('choice_list_id', self::district(Template::query()->findOrFail($form->template_id))->id)
            ->whereNull('owner_id')
            ->whereDoesntHave('hiddenBy')
            ->orderBy('id')
            ->firstOrFail();

        app(HideChoice::class)->handle(self::actor(), $form->refresh(), $district);
    }

    /** A template of one text question and no file, for the steps that need a second form quickly. */
    public static function smallTemplate(string $title): Template
    {
        return self::import($title, XlsForm::small('synthetic_small', title: $title));
    }

    public static function formFor(Template $template, Team $team): Form
    {
        return app(CreateForm::class)->handle(self::actor(), $template->refresh(), $team);
    }

    public static function deploy(Form $form): Operation
    {
        return app(DeployDraft::class)->handle(self::actor(), $form->refresh())->refresh();
    }

    public static function publish(Form $form): Operation
    {
        return app(PublishForm::class)->handle(self::actor(), $form->refresh())->refresh();
    }

    /** The finished run's own account of itself, for the message of a failed expectation. It is already redacted. */
    public static function outcome(Operation $operation): string
    {
        return (string) json_encode(['status' => $operation->status->value, 'step' => $operation->step, 'errors' => $operation->errors]);
    }

    /** The id of the project ODK Central holds for the form's owner. */
    public static function projectIdOf(Form $form): int
    {
        return (int) Project::query()->where('owner_key', $form->owner_id)->sole()->central_project_id;
    }

    public static function draftBuildOf(Form $form): ?FormBuild
    {
        return FormBuild::query()->find($form->refresh()->draft_build_id);
    }

    public static function publishedBuildOf(Form $form): ?FormBuild
    {
        return FormBuild::query()->find($form->refresh()->published_build_id);
    }

    /**
     * The requests that write to ODK Central among these.
     *
     * @param  list<string>  $requests
     * @return list<string>
     */
    public static function writes(array $requests): array
    {
        return array_values(array_filter($requests, fn (string $request): bool => ! str_starts_with($request, 'GET ')));
    }

    private static function import(string $title, string $workbook): Template
    {
        $template = app(CreateTemplate::class)->handle(self::actor(), $title);
        $import = app(ImportTemplate::class)->handle(self::actor(), $template, new WorkbookUpload($workbook, 'template.xlsx'))->refresh();

        if ($import->status !== OperationStatus::Succeeded) {
            throw new RuntimeException('The template was not imported: '.self::outcome($import));
        }

        return $template->refresh();
    }

    private static function csv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'odk-link-e2e-');

        if ($path === false) {
            throw new RuntimeException('No temporary file could be made for an attachment.');
        }

        file_put_contents($path, $contents);
        register_shutdown_function(fn () => @unlink($path));

        return $path;
    }
}

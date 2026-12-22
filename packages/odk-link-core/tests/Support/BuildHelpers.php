<?php

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentChoiceList;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentFile;
use Stats4sd\OdkLink\Core\Forms\Build\AttachmentCollector;
use Stats4sd\OdkLink\Core\Forms\Build\BuildInputs;
use Stats4sd\OdkLink\Core\Forms\Build\BuildSnapshot;
use Stats4sd\OdkLink\Core\Forms\Build\FormBuilder;
use Stats4sd\OdkLink\Core\Forms\Build\XlsformWriter;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** A temporary file holding these bytes, removed when the process ends. */
function fileWith(string $bytes, string $extension = 'bin'): string
{
    $path = WorkbookBuilder::temporaryPath($extension);
    file_put_contents($path, $bytes);

    return $path;
}

function templateAttachment(Template $template, string $name): TemplateAttachment
{
    return TemplateAttachment::query()->where('template_id', $template->id)->where('name', $name)->sole();
}

/** Supplies the file of one attachment of the template, as the system. */
function supplyFile(Template $template, string $name, ?string $bytes = null): TemplateAttachment
{
    return app(SetAttachmentFile::class)->handle(asSystem(), templateAttachment($template, $name), fileWith($bytes ?? "bytes of {$name}"), $name);
}

/**
 * Supplies every attachment of the template, so its forms can be built: the named ones as the CSV of a
 * choice list of the template, the rest as a file of their own.
 *
 * @param  array<string, string>  $fromLists  Attachment name => list name.
 */
function supplyAttachments(Template $template, array $fromLists = ['villages.csv' => 'district']): void
{
    foreach (TemplateAttachment::query()->where('template_id', $template->id)->orderBy('id')->get() as $attachment) {
        if (isset($fromLists[$attachment->name])) {
            app(SetAttachmentChoiceList::class)->handle(asSystem(), $attachment, baseList($template, $fromLists[$attachment->name]));
        } else {
            supplyFile($template, $attachment->name);
        }
    }
}

/**
 * The committed template with every attachment supplied, and one team's form of it with no stale mark: a
 * form that builds. `prepareImports()` must have run.
 *
 * @return array{0: Form, 1: Template, 2: Team}
 */
function buildableForm(string $workbook = 'template-v1.xlsx'): array
{
    $template = importedTemplate($workbook);
    supplyAttachments($template);
    $team = Team::factory()->create();
    $form = formOf($template, $team);
    clearStale($form);

    return [$form->refresh(), $template, $team];
}

/** Takes the snapshot of a form inside a transaction, as the deploy job will. */
function snapshotOf(Form $form, ?int $requestedBy = null): BuildSnapshot
{
    return DB::transaction(fn (): BuildSnapshot => app(FormBuilder::class)->snapshot($form->refresh(), $requestedBy));
}

/** What a build of the form would be made from now. Nothing is written. */
function buildInputsOf(Form $form): BuildInputs
{
    $definition = resolveForm($form);

    return BuildInputs::of($definition, app(AttachmentCollector::class)->collect($definition)[0]);
}

/**
 * Writes the workbook of a manifest and reads it back with the workbook reader of the import.
 *
 * @param  array<string, mixed>  $manifest
 * @return array<string, array{headers: list<string>, rows: list<array<string, string>>}> By sheet; each row as heading => value, blank cells absent.
 */
function writtenWorkbook(array $manifest, string $version = '20260101000000.1'): array
{
    $path = WorkbookBuilder::temporaryPath();
    (new XlsformWriter)->write($manifest, $version, $path);

    $sheets = [];

    foreach ((new WorkbookReader)->read($path)->sheets as $name => $sheet) {
        $headers = [];

        foreach ($sheet->headers as $header) {
            $headers[$header->column] = $header->original;
        }

        $sheets[$name] = [
            'headers' => array_values($headers),
            'rows' => array_map(function ($row) use ($headers): array {
                $cells = [];

                foreach ($row->cells as $column => $value) {
                    $cells[$headers[$column]] = $value;
                }

                return $cells;
            }, $sheet->rows),
        ];
    }

    return $sheets;
}

/**
 * The rows of one sheet whose column holds the value.
 *
 * @param  array<string, array{headers: list<string>, rows: list<array<string, string>>}>  $workbook
 * @return list<array<string, string>>
 */
function writtenRows(array $workbook, string $sheet, string $column, string $value): array
{
    return array_values(array_filter($workbook[$sheet]['rows'], fn (array $row): bool => ($row[$column] ?? null) === $value));
}

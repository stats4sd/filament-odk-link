<?php

/**
 * U5, U7: a stock Filament delete on a guarded core model is safe. The model refuses, the action reports the
 * reason to the user, nothing is deleted and no request ends in a server error.
 */

use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Templates\Pages\ListTemplates;
use Stats4sd\OdkLink\Filament\Tests\Models\Team;
use Stats4sd\OdkLink\Filament\Tests\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;

beforeEach(function () {
    Filament::setCurrentPanel('odk');

    actingAs(User::create([
        'name' => 'Platform Admin',
        'email' => 'admin@example.test',
        'password' => 'not-a-real-password',
    ]));
});

function templateWithForm(string $title): Template
{
    $template = Template::factory()->create(['title' => $title]);

    // The form factory needs a factory on the owner model, which this suite's Team double does not have.
    Form::create([
        'template_id' => $template->getKey(),
        'owner_id' => Team::create(['name' => 'Kenya Team'])->getKey(),
        'title' => 'Kenya baseline',
        'central_form_id' => 'kenya_baseline',
    ]);

    return $template;
}

it('reports the refusal and deletes nothing when a template with a form is deleted', function () {
    $template = templateWithForm('Baseline <b>survey</b>');

    Livewire::test(ListTemplates::class)
        ->callAction(TestAction::make(DeleteAction::class)->table($template))
        ->assertHasNoActionErrors()
        ->assertNotified('Baseline &lt;b&gt;survey&lt;/b&gt; cannot be deleted. One form uses it.');

    assertModelExists($template);
    expect(Form::query()->where('template_id', $template->getKey())->count())->toBe(1);
});

it('deletes a template nothing depends on, with the stock success message', function () {
    $template = Template::factory()->create();

    Livewire::test(ListTemplates::class)
        ->callAction(TestAction::make(DeleteAction::class)->table($template))
        ->assertNotified('Deleted');

    assertModelMissing($template);
});

it('reports a delete the database stops on a foreign key instead of failing the request', function () {
    $template = Template::factory()->create();
    Module::factory()->create(['template_id' => $template->getKey()]);

    Livewire::test(ListTemplates::class)
        ->callAction(TestAction::make(DeleteAction::class)->table($template))
        ->assertNotified('This cannot be deleted because other records still depend on it.');

    assertModelExists($template);
});

it('deletes only the unblocked templates of a bulk delete and keeps the blocked one', function () {
    $blocked = templateWithForm('Baseline survey');
    $free = Template::factory()->create();

    Livewire::test(ListTemplates::class)
        ->selectTableRecords([$blocked, $free])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified();

    assertModelExists($blocked);
    assertModelMissing($free);
});

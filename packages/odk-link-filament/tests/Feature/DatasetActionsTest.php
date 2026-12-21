<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Stats4sd\OdkLink\Core\Models\OdkLink\Dataset;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\DatasetResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\Pages\CreateDataset;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\Pages\EditDataset;
use Stats4sd\OdkLink\Filament\Tests\Models\Team;
use Stats4sd\OdkLink\Filament\Tests\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertModelMissing;

function arrangeDatasetActions(object $test): void
{
    Filament::setCurrentPanel('odk');

    actingAs(User::create([
        'name' => 'Platform Admin',
        'email' => 'admin@example.test',
        'password' => 'not-a-real-password',
    ]));
}

it('creates a dataset owned by the chosen team when the create form is submitted', function () {
    arrangeDatasetActions($this);
    $team = Team::create(['name' => 'Soil Survey Team']);

    Livewire::test(CreateDataset::class)
        ->fillForm([
            'owner_id' => $team->getKey(),
            'name' => 'farms',
            'description' => 'Farms visited during the baseline survey.',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(DatasetResource::getUrl('index'));

    assertDatabaseHas(Dataset::class, [
        'name' => 'farms',
        'description' => 'Farms visited during the baseline survey.',
        'owner_id' => $team->getKey(),
    ]);
})->skip(restoreIn('C2a models stage', 'C2a', 'U25: DatasetResource was removed; the executed Filament action proof moves to a test-only fixture resource over Language'));

it('rejects a dataset with no name and stores nothing', function () {
    arrangeDatasetActions($this);
    Livewire::test(CreateDataset::class)
        ->fillForm([
            'name' => null,
            'description' => 'Farms visited during the baseline survey.',
        ])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required'])
        ->assertNoRedirect();

    expect(Dataset::query()->count())->toBe(0);
})->skip(restoreIn('C2a models stage', 'C2a', 'U25: DatasetResource was removed; the executed Filament action proof moves to a test-only fixture resource over Language'));

it('deletes the dataset when the delete action on the edit page is confirmed', function () {
    arrangeDatasetActions($this);
    $dataset = Dataset::create(['name' => 'villages', 'description' => 'Villages in the study area.']);

    Livewire::test(EditDataset::class, ['record' => $dataset->getKey()])
        ->callAction(DeleteAction::class)
        ->assertHasNoActionErrors()
        ->assertRedirect(DatasetResource::getUrl('index'));

    assertModelMissing($dataset);
})->skip(restoreIn('C2a models stage', 'C2a', 'U25: DatasetResource was removed; the executed Filament action proof moves to a test-only fixture resource over Language'));

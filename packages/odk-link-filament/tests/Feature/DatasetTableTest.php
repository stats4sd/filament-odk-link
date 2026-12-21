<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Filament\Facades\Filament;
use Livewire\Livewire;
use Stats4sd\OdkLink\Core\Models\OdkLink\Dataset;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\DatasetResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\Pages\ListDatasets;

function arrangeDatasetTable(object $test): void
{
    Filament::setCurrentPanel('odk');
}

it('links dataset rows to the view page of the panel the plugin is registered on', function () {
    arrangeDatasetTable($this);
    $dataset = Dataset::create(['name' => 'households']);

    $url = DatasetResource::getUrl('view', ['record' => $dataset]);

    expect($url)->toContain('/odk/');

    Livewire::test(ListDatasets::class)
        ->assertSuccessful()
        ->assertSee($url, escape: false);
})->skip(restoreIn('7a', 'U25', 'DatasetResource was removed; row links must resolve on a panel whose id is not admin'));

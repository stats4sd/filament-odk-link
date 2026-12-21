<?php

/** The skipped bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\ChoiceListResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\Datasets\DatasetResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\XlsformModules\XlsformModuleResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\XlsformModuleVersions\XlsformModuleVersionResource;
use Stats4sd\OdkLink\Filament\OdkAdmin\Resources\XlsformTemplates\XlsformTemplateResource;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('serves the admin login page', function () {
    get('/admin/login')->assertOk();
});

it('redirects guests from the admin dashboard to login', function () {
    get('/admin')->assertRedirect('/admin/login');
});

it('renders the admin dashboard for a seeded admin', function () {
    actingAs(seededAdmin());

    get('/admin')->assertOk();
});

it('renders every package resource index page', function (string $resource) {
    actingAs(seededAdmin());

    get($resource::getUrl('index'))->assertOk();
})->with([
    'templates' => XlsformTemplateResource::class,
    'modules' => XlsformModuleResource::class,
    'module versions' => XlsformModuleVersionResource::class,
    'datasets' => DatasetResource::class,
    'choice lists' => ChoiceListResource::class,
])->skip(restoreIn('7a', 'U25', 'the five old resources were removed; every 7a resource index page renders for the seeded admin'));

it('renders the template view and edit pages for an imported template')
    ->todo('needs a fixture xlsx run through the import pipeline; see RESTRUCTURING.md step 5/6');

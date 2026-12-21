<?php

use App\Models\Team;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Filament\OdkLinkFilamentServiceProvider;

it('registers the core and Filament package service providers once each', function () {
    expect(app()->getProviders(OdkLinkCoreServiceProvider::class))->toHaveCount(1);
    expect(app()->getProviders(OdkLinkFilamentServiceProvider::class))->toHaveCount(1);
    expect(app(OdkLinkService::class))->toBeInstanceOf(OdkLinkService::class);
});

it('creates the permission and host tables from the migrations', function () {
    foreach (['teams', 'team_user', 'users', 'notifications', 'roles'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
});

it('creates the package tables from the published migrations', function () {
    foreach (['media', 'xlsform_templates', 'xlsforms', 'platforms', 'submissions'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
})->skip(restoreIn('C2a schema stage', 'C2a', 'L53: the old published migrations were removed; assert the media table and the re-published odk_ tables'));

it('resolves the form owner to the host Team model', function () {
    expect(config('odk-link.models.form_owner'))->toBe(Team::class);
    expect(config('odk-link.odk.url'))->toBeEmpty();
});

<?php

use App\Models\Team;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Filament\OdkLinkFilamentServiceProvider;

it('registers the core and Filament package service providers once each', function () {
    expect(app()->getProviders(OdkLinkCoreServiceProvider::class))->toHaveCount(1);
    expect(app()->getProviders(OdkLinkFilamentServiceProvider::class))->toHaveCount(1);
    expect(app(WorkbookChecker::class))->toBeInstanceOf(CentralWorkbookChecker::class);
});

it('creates the permission and host tables from the migrations', function () {
    foreach (['teams', 'team_user', 'users', 'notifications', 'roles'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
});

it('creates the media table and the package tables from the published migrations', function () {
    foreach (['media', 'odk_languages', 'odk_templates', 'odk_forms', 'odk_operations', 'odk_submissions', 'odk_entities'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
});

it('resolves the form owner to the host Team model', function () {
    expect(config('odk-link.models.form_owner'))->toBe(Team::class);
    expect(config('odk-link.odk.url'))->toBeEmpty();
});

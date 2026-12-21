<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModuleVersion;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformTemplate;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function arrangeXlsformSync(object $test): void
{
    $test->team = Team::factory()->create();
}

// Inserted at the DB level (not Xlsform::create()) to skip the model's heavy
// booted() hooks (ODK Central calls, media, auto-syncWithTemplate on save) -
// same convention as makeXlsformTemplate()/addModuleVersion() in tests/Pest.php.
function makeXlsformFor(XlsformTemplate $template, Team $team): Xlsform
{
    $id = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $template->id,
        'owner_id' => $team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Xlsform::find($id);
}

it('attaches only the global default version for a plain module', function () {
    arrangeXlsformSync($this);
    $template = makeXlsformTemplate();
    addModuleVersion($template, 'Metadata', ['default_order' => 1]);

    $xlsform = makeXlsformFor($template, $this->team);
    $xlsform->syncWithTemplate();

    $versions = $xlsform->xlsformModuleVersions()->get();

    expect($versions)->toHaveCount(1);
    expect($versions->first()->name)->toBe('Global Metadata');
    expect($versions->first()->pivot->order)->toBe(1);
})->skip(restoreIn('C4', 'L21, L24', 'Xlsform::syncWithTemplate was removed; re-point at C4 form resolution'));

it('attaches both the global and a local version when can_be_extended is true', function () {
    arrangeXlsformSync($this);
    $template = makeXlsformTemplate();
    addModuleVersion($template, 'HDDS', ['default_order' => 1, 'can_be_extended' => true]);

    $xlsform = makeXlsformFor($template, $this->team);
    $xlsform->syncWithTemplate();

    $versions = $xlsform->xlsformModuleVersions()->get();

    expect($versions)->toHaveCount(2);
    expect($versions[0]->name)->toBe('Global HDDS');
    expect($versions[0]->pivot->order)->toBe(1);
    expect($versions[1]->name)->toBe('Local HDDS');
    expect($versions[1]->pivot->order)->toBe(2);
    expect($versions[1]->owner_id)->toBe($this->team->id);
})->skip(retireWithApproval('D19', 'extension variants are out of the first release'));

it('attaches a local version if exists when can_be_replaced is true, and falls back to the global default if a local version doesnt exist', function () {
    arrangeXlsformSync($this);
    $template = makeXlsformTemplate();
    $globalVersion = addModuleVersion($template, 'locations', ['default_order' => 1, 'can_be_replaced' => true]);

    $xlsform = makeXlsformFor($template, $this->team);

    // without a local version of the module to replace it with, check that the Xlsform defaults to the Global module.
    $xlsform->syncWithTemplate();

    $versions = $xlsform->xlsformModuleVersions()->get();

    expect($versions)->toHaveCount(1);
    expect($versions->first()->name)->toBe('Global locations');
    expect($versions->first()->owner_id)->toBe(null);
    expect($versions->first()->pivot->order)->toBe(1);

    XlsformModuleVersion::create([
        'xlsform_module_id' => $globalVersion->xlsform_module_id,
        'name' => 'Local locations',
        'owner_id' => $this->team->id,
    ]);

    $xlsform->syncWithTemplate();

    $versions = $xlsform->xlsformModuleVersions()->get();

    expect($versions)->toHaveCount(1);
    expect($versions->first()->name)->toBe('Local locations');
    expect($versions->first()->owner_id)->toBe($this->team->id);
    expect($versions->first()->pivot->order)->toBe(1);
})->skip(restoreIn('C4', 'L21, L24', 'Xlsform::syncWithTemplate was removed; re-point at C4 form resolution'));

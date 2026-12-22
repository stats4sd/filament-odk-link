<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\GetsModuleNamesPerRow;

// A bare host for the trait under test.
function moduleResolver(): object
{
    return new class
    {
        use GetsModuleNamesPerRow;
    };
}

it('resolves the module version by the row module column when present', function () {
    $template = makeXlsformTemplate();
    $intro = addModuleVersion($template, 'intro');
    addModuleVersion($template, 'demographics');

    $template->load('xlsformModules.defaultXlsformVersion');

    $row = collect(['module' => 'intro', 'type' => 'text', 'name' => 'q1']);

    $result = moduleResolver()->getModuleVersionAndNameFromRow($row, $template);

    expect($result->id)->toBe($intro->id);
})->skip(restoreIn('C3', 'L65', 'GetsModuleNamesPerRow was removed; rows resolve their module by the module column'));

<?php

/*
 * C4 design, section 3: every action that writes an owner's content under a template does it inside
 * `Forms\OwnerContent::change()`, which takes the template's shared lock, locks the form and marks it. An
 * action that opened its own transaction could write beside a running import.
 */

it('writes an owner\'s content only inside an owner change', function (string $action) {
    $source = php_strip_whitespace(dirname(__DIR__, 2) . "/src/Actions/{$action}.php");

    expect($source)->toContain('OwnerContent $content', '$this->content->change(', '$this->gate->authorize(')
        ->not->toContain('transaction(', 'TemplateLock', 'MarkFormsStale $', 'DB::');
})->with(fn (): array => ownerContentActions());

it('lists every action that takes a form and changes it', function () {
    $taking = [];

    foreach (glob(dirname(__DIR__, 2) . '/src/Actions/*.php') as $file) {
        $source = php_strip_whitespace($file);

        if (preg_match('/function handle\(Actor \$by, Form \$form/', $source) === 1 && str_contains($source, 'Access::Change')) {
            $taking[] = basename($file, '.php');
        }
    }

    // Deleting and syncing a form are not changes to an owner's content: they have their own transactions.
    expect(array_values(array_diff($taking, ['DeleteForm', 'SyncFormWithTemplate'])))->toEqualCanonicalizing(ownerContentActions());
});

/** @return list<string> */
function ownerContentActions(): array
{
    return [
        'SetFormModules', 'AddOwnerChoice', 'UpdateOwnerChoice', 'DeleteOwnerChoice', 'HideChoice', 'UnhideChoice', 'SetOwnerText',
        'CopyModuleForOwner', 'ReplaceModule', 'ImportModuleReplacement', 'DiscardReplacement', 'ConfirmReplacement',
        'CreateOwnerModule', 'UpdateOwnerModule', 'DeleteOwnerModule', 'AddOwnerQuestion', 'UpdateOwnerQuestion', 'DeleteOwnerQuestion',
        'CreateOwnerChoiceList', 'DeleteOwnerChoiceList',
    ];
}

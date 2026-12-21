<?php

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateValidator;
use Stats4sd\OdkLink\Core\Imports\XlsImport;

it('the generic XlsImport reads survey, choices and settings sheets', function () {
    expect(array_keys((new XlsImport)->sheets()))->toContain('survey', 'choices', 'settings', 'entities');
});

it('the validator reads the survey and choices sheets', function () {
    expect(array_keys((new XlsformTemplateValidator)->sheets()))->toBe(['survey', 'choices']);
});

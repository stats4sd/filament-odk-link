<?php

/*
 * C3 design, section 5: base content is removed in two places only. The import's sweep removes what left
 * the workbook, by id; the delete actions remove a whole template or form. Nothing else in the package
 * issues a delete against a content table, so nothing else has to prove it cannot reach an owner's rows.
 *
 * `SetDataMapping` (C4) removes the default data table a mapping leaves behind, by the import's own rule.
 */

it('deletes from a content table only in the import and in the delete actions', function () {
    $root = dirname(__DIR__, 2);
    $tables = 'odk_modules|odk_module_variants|odk_survey_rows|odk_choice_lists|odk_choices|odk_hidden_choices|odk_texts|odk_template_attachments|odk_data_mappings|odk_data_tables|odk_variables';
    $allowed = ['src/Imports/Template/', 'src/Deletion/', 'src/Actions/DeleteTemplate.php', 'src/Actions/DeleteForm.php', 'src/Actions/SetDataMapping.php'];
    $violations = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src")) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1);

        if (array_any($allowed, fn (string $prefix): bool => str_starts_with($relative, $prefix))) {
            continue;
        }

        if (preg_match("/table\\('(?:{$tables})'[^;]*->delete\\(/", php_strip_whitespace($file->getPathname())) === 1) {
            $violations[] = $relative;
        }
    }

    expect($violations)->toBe([]);
});

it('sweeps by id alone: no statement of the sweeper names an owner, a template or a parent', function () {
    $source = php_strip_whitespace(dirname(__DIR__, 2) . '/src/Imports/Template/TemplateSweeper.php');

    preg_match_all('/->table\(\$table\)->(\w+)\(([^)]*)\)/', $source, $statements, PREG_SET_ORDER);

    expect($statements)->toHaveCount(2)
        ->and(array_map(fn (array $statement): string => "{$statement[1]}({$statement[2]})", $statements))->toBe(["whereIn('id', \$chunk)", "whereIn('id', \$chunk)"])
        ->and($source)->not->toContain("->where('", 'owner_id', 'template_id', 'DB::', '->query()');
});

<?php

/*
 * C4 design, section 7 (L25): `ModuleContent` is the whole content of one module variant as a value. It
 * derives what a workbook derives (closing-row names, paths, lists, files), reports every reason it cannot
 * be stored, and hashes by the recipe of the template's content hash, so content from a workbook, from a
 * host and from storage can be compared.
 */

use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;

/** A question row with an English label. */
function moduleContentQuestion(string $name, string $type = 'text', array $texts = ['label' => ['en' => 'A label']]): ModuleRow
{
    return new ModuleRow($name, $type, texts: $texts);
}

/**
 * The reasons the content cannot be stored, in the order found.
 *
 * @param  list<ModuleRow>  $rows
 * @return list<string>
 */
function moduleContentReasons(array $rows, array $installedTags = ['en', 'fr']): array
{
    return array_column((new ModuleContent($rows))->problems($installedTags), 'reason');
}

describe('structure', function () {
    it('names a closing row after the group or repeat it closes, and gives each row the path of what encloses it', function () {
        $content = new ModuleContent([
            new ModuleRow('hh_group', 'begin group'),
            moduleContentQuestion('respondent'),
            new ModuleRow('crop_rep', 'begin_repeat'),
            moduleContentQuestion('crop'),
            new ModuleRow('', 'end repeat'),
            new ModuleRow('ignored', 'end_group'),
            moduleContentQuestion('thanks', 'note'),
        ]);

        expect(array_column($content->rows, 'path', 'name'))->toBe([
            'hh_group' => '',
            'respondent' => '/hh_group',
            'crop_rep' => '/hh_group',
            'crop' => '/hh_group/crop_rep',
            '__end:crop_rep' => '/hh_group',
            '__end:hh_group' => '',
            'thanks' => '',
        ])
            ->and(array_column($content->rows, 'position'))->toBe([1, 2, 3, 4, 5, 6, 7])
            ->and(array_column($content->rows, 'isClosing'))->toBe([false, false, false, false, true, true, false])
            ->and($content->names())->toBe(['hh_group', 'respondent', 'crop_rep', 'crop', 'thanks'])
            ->and($content->questionCount())->toBe(3)
            ->and($content->problems(['en']))->toBe([]);
    });

    it('takes the list a select uses and the file a question reads from the type', function () {
        $content = new ModuleContent([
            moduleContentQuestion('crop', 'select_one crops'),
            moduleContentQuestion('uses', 'select_multiple  crop_use'),
            moduleContentQuestion('second_crop', 'select_one crops'),
            moduleContentQuestion('village', 'select_one_from_file villages.csv'),
            moduleContentQuestion('prices', 'csv-external'),
            moduleContentQuestion('name'),
        ]);

        expect($content->listNames())->toBe(['crops', 'crop_use'])
            ->and(array_column($content->rows, 'listName', 'name'))->toBe(['crop' => 'crops', 'uses' => 'crop_use', 'second_crop' => 'crops', 'village' => null, 'prices' => null, 'name' => null])
            ->and(array_column($content->rows, 'attachmentName', 'name'))->toBe(['crop' => null, 'uses' => null, 'second_crop' => null, 'village' => 'villages.csv', 'prices' => 'prices.csv', 'name' => null]);
    });

    it('hands back the rows it was given', function () {
        $rows = [moduleContentQuestion('one'), moduleContentQuestion('two')];

        expect((new ModuleContent($rows))->moduleRows())->toBe($rows);
    });
});

describe('problems', function () {
    it('finds nothing wrong with content that can be stored', function () {
        expect(moduleContentReasons([
            new ModuleRow('g', 'begin group', texts: ['label' => ['en' => 'Group', 'fr' => 'Groupe']]),
            moduleContentQuestion('q-1.a_B', texts: ['label' => ['en' => 'Q'], 'hint' => ['fr' => 'Indice'], 'constraint_message' => ['en' => 'No']]),
            new ModuleRow('', 'end group'),
        ]))->toBe([]);
    });

    it('reports groups and repeats that do not close as they opened', function (array $rows, array $positions) {
        $problems = (new ModuleContent($rows))->problems(['en']);

        expect(array_column($problems, 'reason'))->toBe(array_fill(0, count($positions), OwnerContentRefused::CONTENT_UNBALANCED))
            ->and(array_column(array_column($problems, 'params'), 'position'))->toBe($positions);
    })->with([
        'a closing row with nothing open' => [[moduleContentQuestion('q'), new ModuleRow('', 'end group')], [2]],
        'a group that is never closed' => [[new ModuleRow('g', 'begin group'), moduleContentQuestion('q')], [2]],
        'a group closed as a repeat' => [[new ModuleRow('g', 'begin group'), moduleContentQuestion('q'), new ModuleRow('', 'end repeat')], [3]],
        'a repeat closed as a group' => [[new ModuleRow('r', 'begin repeat'), moduleContentQuestion('q'), new ModuleRow('', 'end group')], [3]],
        'two closing rows for one group' => [[new ModuleRow('g', 'begin group'), moduleContentQuestion('q'), new ModuleRow('', 'end group'), new ModuleRow('', 'end group')], [4]],
    ]);

    it('reports content with no question', function (array $rows) {
        expect(moduleContentReasons($rows))->toBe([OwnerContentRefused::REPLACEMENT_EMPTY]);
    })->with([
        'no row at all' => [[]],
        'only a group' => [[new ModuleRow('g', 'begin group'), new ModuleRow('', 'end group')]],
    ]);

    it('reports a name ODK cannot use for a question', function (string $name) {
        $problems = (new ModuleContent([moduleContentQuestion($name)]))->problems(['en']);

        expect($problems)->toBe([['reason' => OwnerContentRefused::QUESTION_NAME_INVALID, 'params' => ['name' => $name]]]);
    })->with([
        'empty' => [''],
        'starting with a digit' => ['1st'],
        'white space' => ['has space'],
        'a trailing line break' => ["name\n"],
        '256 characters' => [str_repeat('a', 256)],
    ]);

    it('accepts a name of 255 characters', function () {
        expect(moduleContentReasons([moduleContentQuestion(str_repeat('a', 255))]))->toBe([]);
    });

    it('reports a name used twice, groups and repeats included', function () {
        $problems = (new ModuleContent([
            new ModuleRow('crop', 'begin repeat'),
            moduleContentQuestion('crop'),
            new ModuleRow('', 'end repeat'),
            moduleContentQuestion('area'),
        ]))->problems(['en']);

        expect($problems)->toBe([['reason' => OwnerContentRefused::QUESTION_NAME_TAKEN, 'params' => ['name' => 'crop']]]);
    });

    it('reports a row with no type', function (string $type) {
        $problems = (new ModuleContent([moduleContentQuestion('untyped', $type), moduleContentQuestion('typed')]))->problems(['en']);

        expect($problems)->toBe([['reason' => OwnerContentRefused::QUESTION_TYPE_MISSING, 'params' => ['name' => 'untyped']]]);
    })->with(['empty' => [''], 'blank' => ['  ']]);

    it('reports text in a field that does not exist', function () {
        $problems = (new ModuleContent([moduleContentQuestion('q', texts: ['label' => ['en' => 'Q'], 'caption' => ['en' => 'C']])]))->problems(['en']);

        expect($problems)->toBe([['reason' => OwnerContentRefused::TEXT_FIELD_UNKNOWN, 'params' => ['field' => 'caption']]]);
    });

    it('reports text in a language that is not installed', function () {
        $problems = (new ModuleContent([moduleContentQuestion('q', texts: ['label' => ['en' => 'Q', 'sw' => 'S'], 'hint' => ['x-none' => 'H']])]))->problems(['en', 'fr']);

        expect($problems)->toBe([
            ['reason' => OwnerContentRefused::LANGUAGE_UNKNOWN, 'params' => ['language' => 'sw']],
            ['reason' => OwnerContentRefused::LANGUAGE_UNKNOWN, 'params' => ['language' => 'x-none']],
        ]);
    });

    it('reports every problem at once, each once', function () {
        $reasons = moduleContentReasons([
            new ModuleRow('g', 'begin group'),
            moduleContentQuestion('bad name', texts: ['label' => ['sw' => 'S']]),
            moduleContentQuestion('twice', texts: ['label' => ['sw' => 'S']]),
            moduleContentQuestion('twice', ''),
            moduleContentQuestion('captioned', texts: ['caption' => ['en' => 'C']]),
        ]);

        expect($reasons)->toEqualCanonicalizing([
            OwnerContentRefused::CONTENT_UNBALANCED,
            OwnerContentRefused::QUESTION_NAME_INVALID,
            OwnerContentRefused::LANGUAGE_UNKNOWN,
            OwnerContentRefused::QUESTION_NAME_TAKEN,
            OwnerContentRefused::QUESTION_TYPE_MISSING,
            OwnerContentRefused::TEXT_FIELD_UNKNOWN,
        ]);
    });
});

describe('hash', function () {
    it('is the content hash of the workbook module it was made from', function (string $key) {
        $module = parseWorkbook(workbookPath('template-v1.xlsx'))->module($key);

        expect(ModuleContent::fromParsed($module)->hash())->toBe($module->contentHash);
    })->with(['household', 'crops', 'livelihoods', 'closing']);

    it('is the same for the same rows given again', function () {
        $rows = fn (): array => [
            new ModuleRow('g', 'begin group', ['appearance' => 'field-list']),
            moduleContentQuestion('q', 'select_one crops', ['label' => ['en' => 'Q', 'fr' => 'Q fr'], 'hint' => ['en' => 'H']]),
            new ModuleRow('', 'end group'),
        ];

        expect((new ModuleContent($rows()))->hash())->toBe((new ModuleContent($rows()))->hash());
    });

    it('does not depend on the order the texts of a row are given in', function () {
        $one = new ModuleContent([moduleContentQuestion('q', texts: ['label' => ['en' => 'Q', 'fr' => 'Q fr'], 'hint' => ['en' => 'H']])]);
        $other = new ModuleContent([moduleContentQuestion('q', texts: ['hint' => ['en' => 'H'], 'label' => ['fr' => 'Q fr', 'en' => 'Q']])]);

        expect($other->hash())->toBe($one->hash());
    });

    it('does not depend on the name given to a closing row', function () {
        $rows = fn (string $closingName): array => [new ModuleRow('g', 'begin group'), moduleContentQuestion('q'), new ModuleRow($closingName, 'end group')];

        expect((new ModuleContent($rows('anything')))->hash())->toBe((new ModuleContent($rows('')))->hash());
    });

    it('changes with anything a row holds', function (ModuleRow $changed) {
        $original = new ModuleRow('q', 'text', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q']]);

        expect((new ModuleContent([$changed]))->hash())->not->toBe((new ModuleContent([$original]))->hash());
    })->with([
        'a text' => [new ModuleRow('q', 'text', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q?']])],
        'the language of a text' => [new ModuleRow('q', 'text', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['fr' => 'Q']])],
        'a text more' => [new ModuleRow('q', 'text', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q'], 'hint' => ['en' => 'H']])],
        'the name' => [new ModuleRow('q2', 'text', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q']])],
        'the type' => [new ModuleRow('q', 'integer', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q']])],
        'an expression column' => [new ModuleRow('q', 'text', ['required' => 'no'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Q']])],
        'another column' => [new ModuleRow('q', 'text', ['required' => 'yes'], ['bind::odk:length' => '90'], ['label' => ['en' => 'Q']])],
    ]);

    it('changes when a question moves into a group', function () {
        $inside = new ModuleContent([new ModuleRow('g', 'begin group'), moduleContentQuestion('q'), new ModuleRow('', 'end group')]);
        $after = new ModuleContent([new ModuleRow('g', 'begin group'), new ModuleRow('', 'end group'), moduleContentQuestion('q')]);

        expect($after->hash())->not->toBe($inside->hash());
    });
});

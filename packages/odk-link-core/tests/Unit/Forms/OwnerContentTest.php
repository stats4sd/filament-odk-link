<?php

/* C4 design, section 3: the one transaction an owner's change under a template runs in (L08, L75, F35). */

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function changeOwnerContent(Form $form, Closure $work, string $reason = MarkFormsStale::OWNER_CHOICES): mixed
{
    return app(OwnerContent::class)->change($form, $reason, $work);
}

/**
 * A row of that kind under the template: the template's own when no owner is given, else that owner's.
 * The kinds are the methods of `OwnerChange`.
 */
function ownerChangeRow(string $kind, Template $template, ?Team $owner = null): Model
{
    $ownerId = $owner?->getKey();
    $templateModule = fn (): Module => Module::factory()->create(['template_id' => $template->id]);
    $templateList = fn (): ChoiceList => ChoiceList::factory()->create(['template_id' => $template->id]);
    $variant = fn (): ModuleVariant => ModuleVariant::factory()->create(['module_id' => $templateModule()->id, 'owner_id' => $ownerId]);

    return match ($kind) {
        'list' => ChoiceList::factory()->create(['template_id' => $template->id, 'owner_id' => $ownerId]),
        'choice' => Choice::factory()->create(['choice_list_id' => $templateList()->id, 'owner_id' => $ownerId]),
        'module' => Module::factory()->create(['template_id' => $template->id, 'owner_id' => $ownerId]),
        'variant' => $variant(),
        'row' => SurveyRow::factory()->create(['module_variant_id' => $variant()->id]),
    };
}

dataset('owner change rows', ['list', 'choice', 'module', 'variant', 'row']);

describe('change', function () {
    it('marks the form with the reason only when the change was made', function (bool $made, ?string $expected) {
        $form = formOf(templateWithModules());

        changeOwnerContent($form, function (OwnerChange $change) use ($made): void {
            if ($made) {
                $change->made();
            }
        }, MarkFormsStale::HIDDEN_CHOICES);

        expect(staleReasons($form))->toBe([$form->id => $expected]);
    })->with([
        'made' => [true, MarkFormsStale::HIDDEN_CHOICES],
        'nothing written' => [false, null],
    ]);

    it('hands the closure the form and its template, and returns what the closure returns', function () {
        $template = templateWithModules();
        $team = Team::factory()->create();
        $form = formOf($template, $team);

        $result = changeOwnerContent($form, fn (OwnerChange $change): array => [
            'form' => $change->form->is($form),
            'template' => $change->template->is($template),
            'owner' => $change->ownerId(),
        ]);

        expect($result)->toBe(['form' => true, 'template' => true, 'owner' => $team->id]);
    });

    it('marks no other form of the template and no other form of the owner', function () {
        $template = templateWithModules();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $ofTheTemplate = formOf($template);
        $ofTheOwner = formOf(templateWithModules(), $team);

        changeOwnerContent($form, fn (OwnerChange $change) => $change->made());

        expect(staleReasons($form, $ofTheTemplate, $ofTheOwner))->toBe([
            $form->id => MarkFormsStale::OWNER_CHOICES,
            $ofTheTemplate->id => null,
            $ofTheOwner->id => null,
        ]);
    });

    it('rolls back what the closure wrote and marks nothing when the closure throws', function () {
        $form = formOf(templateWithModules());
        $choice = Choice::factory()->create();

        $change = fn () => changeOwnerContent($form, function (OwnerChange $change) use ($choice): void {
            HiddenChoice::query()->create(['owner_id' => $change->ownerId(), 'choice_id' => $choice->id]);
            $change->made();

            throw new RuntimeException('The change failed after it wrote.');
        });

        expect($change)->toThrow(RuntimeException::class, 'The change failed after it wrote.')
            ->and(HiddenChoice::query()->count())->toBe(0)
            ->and(staleReasons($form))->toBe([$form->id => null]);
    });

    it('takes the template\'s shared lock, then the form\'s row lock, before the closure writes', function () {
        $form = formOf(templateWithModules());
        $choice = Choice::factory()->create();
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        changeOwnerContent($form, function (OwnerChange $change) use ($choice): void {
            HiddenChoice::query()->create(['owner_id' => $change->ownerId(), 'choice_id' => $choice->id]);
        });

        $first = function (string $pattern) use ($statements): ?int {
            foreach ($statements as $index => $sql) {
                if (preg_match($pattern, $sql) === 1) {
                    return $index;
                }
            }

            return null;
        };
        $templateLock = $first('/^select .*`odk_templates`.*(for share|lock in share mode)$/');
        $formLock = $first('/^select .*`odk_forms`.*for update$/');
        $write = $first('/^insert into `odk_hidden_choices`/');

        expect($templateLock)->not->toBeNull()
            ->and($formLock)->toBeGreaterThan($templateLock)
            ->and($write)->toBeGreaterThan($formLock);
    });

    it('leaves a form that is already marked with its earlier time and reason', function () {
        $form = formOf(templateWithModules());
        app(MarkFormsStale::class)->forForms([$form->id], MarkFormsStale::TEMPLATE_IMPORT);
        $before = (array) DB::table('odk_forms')->where('id', $form->id)->sole();
        $this->travel(1)->hours();

        changeOwnerContent($form, fn (OwnerChange $change) => $change->made(), MarkFormsStale::OWNER_TEXT);

        expect((array) DB::table('odk_forms')->where('id', $form->id)->sole())->toBe($before)
            ->and($before['stale_reason'])->toBe(MarkFormsStale::TEMPLATE_IMPORT);
    });
});

describe('the rows a change may touch', function () {
    beforeEach(function () {
        $this->template = templateWithModules();
        $this->team = Team::factory()->create();
        $this->change = new OwnerChange(formOf($this->template, $this->team), $this->template);
    });

    it('returns a row of the template', function (string $kind) {
        $row = ownerChangeRow($kind, $this->template);

        expect($this->change->{$kind}($row)->is($row))->toBeTrue();
    })->with('owner change rows');

    it('returns the owner\'s own row', function (string $kind) {
        $row = ownerChangeRow($kind, $this->template, $this->team);

        expect($this->change->{$kind}($row)->is($row))->toBeTrue();
    })->with('owner change rows');

    it('returns a choice of the owner\'s own list and a row of the owner\'s own module', function () {
        $choice = Choice::factory()->create(['choice_list_id' => ownerChangeRow('list', $this->template, $this->team)->id]);
        $variant = ModuleVariant::factory()->create(['module_id' => ownerChangeRow('module', $this->template, $this->team)->id]);
        $row = SurveyRow::factory()->create(['module_variant_id' => $variant->id]);

        expect($this->change->choice($choice)->is($choice))->toBeTrue()
            ->and($this->change->variant($variant)->is($variant))->toBeTrue()
            ->and($this->change->row($row)->is($row))->toBeTrue();
    });

    it('refuses a row of another template', function (string $kind) {
        $row = ownerChangeRow($kind, templateWithModules());

        expect(fn () => $this->change->{$kind}($row))->toThrow(OwnerMismatch::class);
    })->with('owner change rows');

    it('refuses another owner\'s row of the same template', function (string $kind) {
        $row = ownerChangeRow($kind, $this->template, Team::factory()->create());

        expect(fn () => $this->change->{$kind}($row))->toThrow(OwnerMismatch::class);
    })->with('owner change rows');

    it('refuses a choice of another owner\'s list and a row of another owner\'s module', function () {
        $other = Team::factory()->create();
        $choice = Choice::factory()->create(['choice_list_id' => ownerChangeRow('list', $this->template, $other)->id]);
        $variant = ModuleVariant::factory()->create(['module_id' => ownerChangeRow('module', $this->template, $other)->id]);
        $row = SurveyRow::factory()->create(['module_variant_id' => $variant->id]);

        expect(fn () => $this->change->choice($choice))->toThrow(OwnerMismatch::class)
            ->and(fn () => $this->change->variant($variant))->toThrow(OwnerMismatch::class)
            ->and(fn () => $this->change->row($row))->toThrow(OwnerMismatch::class);
    });

    it('refuses a row that has been deleted', function (string $kind) {
        $row = ownerChangeRow($kind, $this->template, $this->team);
        $row->delete();

        expect(fn () => $this->change->{$kind}($row))->toThrow(OwnerMismatch::class);
    })->with('owner change rows');
});

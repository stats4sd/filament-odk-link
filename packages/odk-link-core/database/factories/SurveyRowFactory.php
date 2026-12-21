<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;

/** @extends Factory<SurveyRow> */
class SurveyRowFactory extends Factory
{
    protected $model = SurveyRow::class;

    public function definition(): array
    {
        return [
            'module_variant_id' => ModuleVariant::factory(),
            'name' => 'question_' . Str::lower(Str::random(10)),
            'type' => 'text',
            'position' => fn (array $attributes): int => (int) SurveyRow::query()->where('module_variant_id', $attributes['module_variant_id'])->max('position') + 1,
            'path' => '',
            'choice_list_id' => null,
            'attachment_name' => null,
            'extra' => [],
            'retired_at' => null,
        ];
    }

    public function select(ChoiceList $list): static
    {
        return $this->state([
            'type' => "select_one {$list->list_name}",
            'choice_list_id' => $list->getKey(),
        ]);
    }

    public function group(): static
    {
        return $this->state(['type' => 'begin group']);
    }

    public function repeat(): static
    {
        return $this->state(['type' => 'begin repeat']);
    }

    /** The row that closes a group. Its name is internal: a colon cannot occur in an XLSForm name. */
    public function closing(string $openerName = 'household'): static
    {
        return $this->state([
            'name' => "__end:{$openerName}",
            'type' => 'end group',
        ]);
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}

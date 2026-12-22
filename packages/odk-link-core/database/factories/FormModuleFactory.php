<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;

/** @extends Factory<FormModule> */
class FormModuleFactory extends Factory
{
    protected $model = FormModule::class;

    /** A module of the form's own template. */
    public function definition(): array
    {
        return [
            'form_id' => Form::factory(),
            'module_id' => fn (array $attributes) => Module::factory()->state([
                'template_id' => Form::query()->findOrFail($attributes['form_id'])->template_id,
            ]),
            'included' => true,
            'position' => 0,
        ];
    }

    public function excluded(): static
    {
        return $this->state(['included' => false]);
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;

/** @extends Factory<HiddenChoice> */
class HiddenChoiceFactory extends Factory
{
    use ResolvesOwners;

    protected $model = HiddenChoice::class;

    public function definition(): array
    {
        return [
            'owner_id' => $this->ownerFactory(),
            'choice_id' => Choice::factory(),
        ];
    }
}

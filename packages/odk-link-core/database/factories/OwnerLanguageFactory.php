<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;

/** @extends Factory<OwnerLanguage> */
class OwnerLanguageFactory extends Factory
{
    use ResolvesOwners;

    protected $model = OwnerLanguage::class;

    public function definition(): array
    {
        return [
            'owner_id' => $this->ownerFactory(),
            'language_id' => Language::factory(),
            'position' => 0,
        ];
    }
}

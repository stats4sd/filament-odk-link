<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/** @extends Factory<Text> */
class TextFactory extends Factory
{
    use ResolvesOwners;

    protected $model = Text::class;

    /** The template's label of a new survey row. */
    public function definition(): array
    {
        return [
            'item_type' => MorphAliases::aliasFor(SurveyRow::class),
            'item_id' => SurveyRow::factory(),
            'field' => TextField::Label,
            'language_id' => Language::factory(),
            'owner_id' => null,
            'text' => fake()->sentence(),
            'source_hash' => null,
        ];
    }

    public function label(): static
    {
        return $this->state(['field' => TextField::Label]);
    }

    public function hint(): static
    {
        return $this->state(['field' => TextField::Hint]);
    }

    /** The survey row or choice the text belongs to. */
    public function forItem(SurveyRow | Choice $item): static
    {
        return $this->state([
            'item_type' => MorphAliases::aliasFor($item::class),
            'item_id' => $item->getKey(),
        ]);
    }
}

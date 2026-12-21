<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Template;

/** @extends Factory<ChoiceList> */
class ChoiceListFactory extends Factory
{
    use ResolvesOwners;

    protected $model = ChoiceList::class;

    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'owner_id' => null,
            'list_name' => 'list_' . Str::lower(Str::random(10)),
            'owners_may_add' => false,
            'owners_may_hide' => false,
            'extra_fields' => [],
            'retired_at' => null,
        ];
    }

    public function ownersMayAdd(): static
    {
        return $this->state(['owners_may_add' => true]);
    }

    public function ownersMayHide(): static
    {
        return $this->state(['owners_may_hide' => true]);
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}

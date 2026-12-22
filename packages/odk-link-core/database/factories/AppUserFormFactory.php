<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Stats4sd\OdkLink\Core\Database\Factories\Concerns\ResolvesOwners;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Form;

/** @extends Factory<AppUserForm> */
class AppUserFormFactory extends Factory
{
    use ResolvesOwners;

    protected $model = AppUserForm::class;

    /** Access to a form of the owner whose project the app user belongs to. */
    public function definition(): array
    {
        return [
            'app_user_id' => AppUser::factory(),
            'form_id' => fn (array $attributes) => Form::factory()->state([
                'owner_id' => AppUser::query()->findOrFail($attributes['app_user_id'])->ownerId() ?? $this->ownerFactory(),
            ]),
            'central_assigned_at' => null,
        ];
    }

    /** ODK Central has the assignment. */
    public function assigned(): static
    {
        return $this->state(['central_assigned_at' => now()]);
    }
}

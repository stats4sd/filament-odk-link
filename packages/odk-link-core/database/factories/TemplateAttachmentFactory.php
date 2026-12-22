<?php

namespace Stats4sd\OdkLink\Core\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;

/** @extends Factory<TemplateAttachment> */
class TemplateAttachmentFactory extends Factory
{
    protected $model = TemplateAttachment::class;

    public function definition(): array
    {
        return [
            'template_id' => Template::factory(),
            'name' => 'file_' . Str::lower(Str::random(10)) . '.csv',
            'source' => AttachmentSource::File,
            'choice_list_id' => null,
            'entity_list_name' => null,
        ];
    }

    public function file(): static
    {
        return $this->state([
            'source' => AttachmentSource::File,
            'choice_list_id' => null,
            'entity_list_name' => null,
        ]);
    }

    /** Delivered from a choice list of the same template. Without a list, one is created in the attachment's template. */
    public function fromChoiceList(?ChoiceList $list = null): static
    {
        return $this->state([
            'source' => AttachmentSource::ChoiceList,
            'choice_list_id' => $list?->getKey()
                ?? fn (array $attributes) => ChoiceList::factory()->state(['template_id' => $attributes['template_id']]),
            'entity_list_name' => null,
        ]);
    }

    public function fromEntityList(string $entityListName = 'farms'): static
    {
        return $this->state([
            'source' => AttachmentSource::EntityList,
            'choice_list_id' => null,
            'entity_list_name' => $entityListName,
        ]);
    }
}

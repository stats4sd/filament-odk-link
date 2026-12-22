<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Stats4sd\OdkLink\Core\Database\Factories\TemplateAttachmentFactory;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;

/** A file a template's questions refer to by name: an uploaded file, a choice list or an entity list. */
#[UseFactory(TemplateAttachmentFactory::class)]
class TemplateAttachment extends Model implements HasMedia, Owned
{
    /** @use HasFactory<TemplateAttachmentFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const string FILE_COLLECTION = 'file';

    protected $table = 'odk_template_attachments';

    protected $fillable = [
        'template_id',
        'name',
        'source',
        'choice_list_id',
        'entity_list_name',
    ];

    protected function casts(): array
    {
        return [
            'source' => AttachmentSource::class,
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::FILE_COLLECTION)
            ->singleFile()
            ->useDisk(OdkLinkStorage::disk());
    }

    public function ownerId(): ?int
    {
        return $this->template?->ownerId();
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** @return BelongsTo<ChoiceList, $this> */
    public function choiceList(): BelongsTo
    {
        return $this->belongsTo(ChoiceList::class);
    }
}

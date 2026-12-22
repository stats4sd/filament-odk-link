<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Stats4sd\OdkLink\Core\Database\Factories\SubmissionAttachmentFactory;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;

/** A file a submission is expected to carry. `fetched_at` is empty until the file is stored. */
#[UseFactory(SubmissionAttachmentFactory::class)]
class SubmissionAttachment extends Model implements HasMedia, Owned
{
    /** @use HasFactory<SubmissionAttachmentFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const string FILE_COLLECTION = 'file';

    protected $table = 'odk_submission_attachments';

    protected $fillable = [
        'submission_id',
        'name',
        'fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'fetched_at' => 'datetime',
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
        return $this->submission?->ownerId();
    }

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }
}

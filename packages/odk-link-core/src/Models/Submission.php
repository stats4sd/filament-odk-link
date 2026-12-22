<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Casts\CentralTimestamp;
use Stats4sd\OdkLink\Core\Database\Factories\SubmissionFactory;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** A submission as ODK Central holds it. Central's times are kept to the millisecond. */
#[UseFactory(SubmissionFactory::class)]
class Submission extends Model implements Owned
{
    /** @use HasFactory<SubmissionFactory> */
    use HasFactory;

    protected $table = 'odk_submissions';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'form_id',
        'form_build_id',
        'central_id',
        'current_instance_id',
        'central_version',
        'review_state',
        'submitter_id',
        'submitter_name',
        'device_id',
        'submitted_at',
        'central_updated_at',
        'edit_count',
        'attachments_expected',
        'attachments_present',
        'content',
    ];

    protected $attributes = [
        'content' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'submitted_at' => CentralTimestamp::class,
            'central_updated_at' => CentralTimestamp::class,
        ];
    }

    public function ownerId(): ?int
    {
        return $this->form?->ownerId();
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /** @return BelongsTo<FormBuild, $this> */
    public function build(): BelongsTo
    {
        return $this->belongsTo(FormBuild::class, 'form_build_id');
    }

    /** @return HasMany<SubmissionAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(SubmissionAttachment::class);
    }

    /** @return HasMany<Record, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }
}

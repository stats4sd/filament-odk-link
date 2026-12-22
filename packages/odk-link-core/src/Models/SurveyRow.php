<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Stats4sd\OdkLink\Core\Database\Factories\SurveyRowFactory;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** One survey sheet row of a module variant. The expression columns are stored exactly as authored and never cast. */
#[UseFactory(SurveyRowFactory::class)]
class SurveyRow extends Model implements Owned
{
    /** @use HasFactory<SurveyRowFactory> */
    use HasFactory;

    protected $table = 'odk_survey_rows';

    protected $fillable = [
        'module_variant_id',
        'name',
        'type',
        'position',
        'path',
        'choice_list_id',
        'attachment_name',
        'relevant',
        'constraint',
        'calculation',
        'required',
        'read_only',
        'default',
        'repeat_count',
        'appearance',
        'parameters',
        'choice_filter',
        'trigger',
        'extra',
        'retired_at',
    ];

    protected $attributes = [
        'extra' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'extra' => 'array',
            'retired_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->variant?->ownerId();
    }

    /** True for the row that closes a group or repeat. It is stored under `__end:{opener}` and is never a question. */
    public function isClosing(): bool
    {
        return str_starts_with((string) $this->name, ParsedSurveyRow::CLOSING_PREFIX);
    }

    /** @return BelongsTo<ModuleVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ModuleVariant::class, 'module_variant_id');
    }

    /** @return BelongsTo<ChoiceList, $this> */
    public function choiceList(): BelongsTo
    {
        return $this->belongsTo(ChoiceList::class);
    }

    /** @return MorphMany<Text, $this> */
    public function texts(): MorphMany
    {
        return $this->morphMany(Text::class, 'item');
    }
}

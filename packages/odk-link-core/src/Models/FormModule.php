<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\FormModuleFactory;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** A form's selection of one module: whether it is included, and where. */
#[UseFactory(FormModuleFactory::class)]
class FormModule extends Model implements Owned
{
    /** @use HasFactory<FormModuleFactory> */
    use HasFactory;

    protected $table = 'odk_form_modules';

    protected $fillable = [
        'form_id',
        'module_id',
        'included',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'included' => 'boolean',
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

    /** @return BelongsTo<Module, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }
}

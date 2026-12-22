<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\AppUserFormFactory;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** An app user's access to one form. `central_assigned_at` is empty until ODK Central has the assignment. */
#[UseFactory(AppUserFormFactory::class)]
class AppUserForm extends Model implements Owned
{
    /** @use HasFactory<AppUserFormFactory> */
    use HasFactory;

    protected $table = 'odk_app_user_forms';

    protected $fillable = [
        'app_user_id',
        'form_id',
    ];

    protected function casts(): array
    {
        return [
            'central_assigned_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->form?->ownerId();
    }

    /** @return BelongsTo<AppUser, $this> */
    public function appUser(): BelongsTo
    {
        return $this->belongsTo(AppUser::class);
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Stats4sd\OdkLink\Core\Database\Factories\AppUserFactory;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** An ODK Central app user of a project. Its token is encrypted at rest and never serialised. */
#[UseFactory(AppUserFactory::class)]
class AppUser extends Model implements Owned
{
    /** @use HasFactory<AppUserFactory> */
    use HasFactory;

    protected $table = 'odk_app_users';

    protected $fillable = [
        'project_id',
        'display_name',
        'scope',
        'central_id',
    ];

    protected $hidden = [
        'token',
    ];

    protected function casts(): array
    {
        return [
            'scope' => AppUserScope::class,
            'token' => 'encrypted',
            'revoked_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->project?->ownerId();
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsToMany<Form, $this> */
    public function forms(): BelongsToMany
    {
        return $this->belongsToMany(Form::class, 'odk_app_user_forms', 'app_user_id', 'form_id')
            ->withPivot('central_assigned_at')
            ->withTimestamps();
    }
}

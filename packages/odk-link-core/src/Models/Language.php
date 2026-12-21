<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\LanguageFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/** A language by its BCP 47 tag. Languages belong to the platform, not to an owner. */
#[UseFactory(LanguageFactory::class)]
class Language extends Model implements Owned, ReportsDeletionImpact
{
    use GuardsDeletion;

    /** @use HasFactory<LanguageFactory> */
    use HasFactory;

    protected $table = 'odk_languages';

    protected $fillable = [
        'tag',
        'name',
    ];

    public function ownerId(): ?int
    {
        return null;
    }

    /** @return HasMany<Text, $this> */
    public function texts(): HasMany
    {
        return $this->hasMany(Text::class);
    }

    /** @return HasMany<OwnerLanguage, $this> */
    public function ownerLanguages(): HasMany
    {
        return $this->hasMany(OwnerLanguage::class);
    }

    /** Refused while any text, owner language or template default uses the language. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, $this->name)
            ->block('in_use', $database->table('odk_texts')->where('language_id', $this->getKey())->count())
            ->block('in_use', $database->table('odk_owner_languages')->where('language_id', $this->getKey())->count())
            ->block('in_use', $database->table('odk_templates')->where('default_language_id', $this->getKey())->count())
            ->build();
    }
}

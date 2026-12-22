<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/** What deleting one row would do, computed from counts before anything is deleted. */
final readonly class DeletionImpact
{
    /** Every package table with an `owner_id` column. Their foreign keys all restrict, so any row stops an owner's deletion. */
    private const array OWNER_TABLES = [
        'odk_templates', 'odk_modules', 'odk_module_variants', 'odk_choice_lists', 'odk_choices', 'odk_hidden_choices',
        'odk_owner_languages', 'odk_texts', 'odk_forms', 'odk_projects', 'odk_operations', 'odk_data_tables',
        'odk_data_mappings', 'odk_variables', 'odk_records', 'odk_entity_lists', 'odk_entities',
    ];

    /**
     * @param  list<DeletionBlocker>  $blockers  Reasons deletion is refused. Empty means deletable.
     * @param  list<DeletionEffect>  $removes  Local rows that will go with it.
     * @param  list<RemoteEffect>  $remote  Central objects that will be deleted or left behind. Empty until C6.
     */
    public function __construct(
        public string $subjectType,
        public int $subjectId,
        public string $label,
        public array $blockers,
        public array $removes,
        public array $remote,
    ) {}

    public function canDelete(): bool
    {
        return $this->blockers === [];
    }

    public function hasBlocker(string $code): bool
    {
        return array_any($this->blockers, fn (DeletionBlocker $blocker): bool => $blocker->code === $code);
    }

    /** @return array{subject: array{type: string, id: int, label: string}, can_delete: bool, blockers: list<array{code: string, count: int, owners: list<int>}>, removes: list<array{kind: string, count: int}>, remote: list<array{kind: string, identifier: string, action: string}>} */
    public function toArray(): array
    {
        return [
            'subject' => ['type' => $this->subjectType, 'id' => $this->subjectId, 'label' => $this->label],
            'can_delete' => $this->canDelete(),
            'blockers' => array_map(fn (DeletionBlocker $blocker): array => $blocker->toArray(), $this->blockers),
            'removes' => array_map(fn (DeletionEffect $effect): array => $effect->toArray(), $this->removes),
            'remote' => array_map(fn (RemoteEffect $effect): array => $effect->toArray(), $this->remote),
        ];
    }

    /**
     * The impact of deleting a host owner. Any ODK Link row that names the owner refuses it: the owner foreign
     * keys all restrict, so the database would refuse anyway, without a reason.
     */
    public static function forOwner(Model & FormOwner $owner): self
    {
        $owner = app(ConfiguredModels::class)->validateOwner($owner);
        $ownerId = (int) $owner->getKey();
        $database = (new Form)->getConnection();

        $builder = DeletionImpactBuilder::forOwner($owner);

        $builder->block(
            'submissions_exist',
            $database->table('odk_submissions')->whereIn('form_id', $database->table('odk_forms')->where('owner_id', $ownerId)->select('id'))->count(),
            [$ownerId],
        );

        foreach (self::OWNER_TABLES as $table) {
            $builder->block('owner_content_exists', $database->table($table)->where('owner_id', $ownerId)->count(), [$ownerId]);
        }

        return $builder->build();
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Operations\OperationSubject;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Collects the counts of one impact. A blocker or effect with a count of zero is left out, and several
 * sources of one blocker code are added together.
 */
final class DeletionImpactBuilder
{
    /** @var array<string, array{count: int, owners: array<int, true>}> */
    private array $blockers = [];

    /** @var array<string, int> */
    private array $removes = [];

    private function __construct(
        private string $subjectType,
        private int $subjectId,
        private string $label,
    ) {}

    /** For a package model. */
    public static function for(Model $subject, ?string $label): self
    {
        return new self(MorphAliases::aliasFor($subject::class), (int) $subject->getKey(), $label ?? "#{$subject->getKey()}");
    }

    public static function forOwner(Model & FormOwner $owner): self
    {
        return new self(OperationSubject::OWNER, (int) $owner->getKey(), $owner->ownerName());
    }

    /** @param  list<int|null>  $ownerIds */
    public function block(string $code, int $count, array $ownerIds = []): self
    {
        if ($count <= 0) {
            return $this;
        }

        $this->blockers[$code] ??= ['count' => 0, 'owners' => []];
        $this->blockers[$code]['count'] += $count;

        foreach ($ownerIds as $ownerId) {
            if ($ownerId !== null) {
                $this->blockers[$code]['owners'][(int) $ownerId] = true;
            }
        }

        return $this;
    }

    /** Counts the rows of the query and names the owners they belong to. */
    public function blockPerOwner(string $code, Builder $query, string $ownerColumn = 'owner_id'): self
    {
        $perOwner = $query->clone()
            ->select($ownerColumn)
            ->selectRaw('count(*) as row_count')
            ->groupBy($ownerColumn)
            ->get();

        return $this->block($code, (int) $perOwner->sum('row_count'), $perOwner->pluck($ownerColumn)->all());
    }

    /** @param  string  $kind  The table name without its `odk_` prefix; `media` for stored files. */
    public function remove(string $kind, int $count): self
    {
        if ($count > 0) {
            $this->removes[$kind] = ($this->removes[$kind] ?? 0) + $count;
        }

        return $this;
    }

    public function build(): DeletionImpact
    {
        $blockers = [];

        foreach ($this->blockers as $code => $blocker) {
            $ownerIds = array_keys($blocker['owners']);
            sort($ownerIds);
            $blockers[] = new DeletionBlocker($code, $blocker['count'], $ownerIds);
        }

        $removes = [];

        foreach ($this->removes as $kind => $count) {
            $removes[] = new DeletionEffect($kind, $count);
        }

        return new DeletionImpact($this->subjectType, $this->subjectId, $this->label, $blockers, $removes, []);
    }
}

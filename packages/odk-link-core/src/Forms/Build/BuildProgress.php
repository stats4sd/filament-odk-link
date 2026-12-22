<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Models\FormBuild;

/**
 * The only writer of what changes on a build after it is made: `step`, `progress`, `schema`, `deployed_at`
 * and `published_at`. Each method is one guarded UPDATE, so it can run outside a transaction between two
 * requests to ODK Central, and running it again changes nothing.
 *
 * `step` is the furthest step a build has reached, for people and for `FormState`. It never decides whether
 * a request is sent: ODK Central is read each time.
 */
class BuildProgress
{
    private const string TABLE = 'odk_form_builds';

    /**
     * Moves `step` forward only, and merges the given keys into `progress`.
     *
     * @param  array<string, mixed>  $progress  A null value removes its key.
     */
    public function reach(FormBuild $build, BuildStep $step, array $progress = []): void
    {
        $steps = array_map(fn (BuildStep $case): string => $case->value, BuildStep::cases());
        $position = (int) array_search($step->value, $steps, true) + 1;
        $placeholders = implode(', ', array_fill(0, count($steps), '?'));

        $assignments = ["step = if(field(step, {$placeholders}) < ?, ?, step)", 'updated_at = ?'];
        $bindings = [...$steps, $position, $step->value, $this->now()];

        if ($progress !== []) {
            $assignments[] = 'progress = json_merge_patch(progress, cast(? as json))';
            $bindings[] = json_encode((object) $progress, JSON_THROW_ON_ERROR);
        }

        $build->getConnection()->update('update ' . self::TABLE . ' set ' . implode(', ', $assignments) . ' where id = ?', [...$bindings, $build->getKey()]);

        $this->reload($build);
    }

    /**
     * The fields ODK Central read from the draft. Written once: a build's schema never changes.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    public function recordSchema(FormBuild $build, array $fields): void
    {
        $build->getConnection()->table(self::TABLE)
            ->where('id', $build->getKey())
            ->whereNull('schema')
            ->update(['schema' => json_encode($fields, JSON_THROW_ON_ERROR), 'updated_at' => $this->now()]);

        $this->reload($build);
    }

    /** The first time only: a draft restored later does not move it. */
    public function recordDeployed(FormBuild $build): void
    {
        $this->recordOnce($build, 'deployed_at');
    }

    /** The first time only. */
    public function recordPublished(FormBuild $build): void
    {
        $this->recordOnce($build, 'published_at');
    }

    private function recordOnce(FormBuild $build, string $column): void
    {
        $now = $this->now();

        $build->getConnection()->update(
            'update ' . self::TABLE . " set {$column} = coalesce({$column}, ?), updated_at = ? where id = ?",
            [$now, $now, $build->getKey()],
        );

        $this->reload($build);
    }

    /** Bound from the application clock, never `NOW()`, so a test can travel. */
    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /** Brings the model in line with its row, without loading the manifest and the mapping again. */
    private function reload(FormBuild $build): void
    {
        $row = $build->getConnection()->table(self::TABLE)
            ->where('id', $build->getKey())
            ->first(['step', 'progress', 'schema', 'deployed_at', 'published_at', 'updated_at']);

        if ($row !== null) {
            $build->setRawAttributes([...$build->getAttributes(), ...(array) $row], true);
        }
    }
}

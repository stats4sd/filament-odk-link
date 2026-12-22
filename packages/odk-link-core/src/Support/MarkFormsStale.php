<?php

namespace Stats4sd\OdkLink\Core\Support;

use Illuminate\Database\Query\Builder;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Marks forms as possibly out of date: what they would be built from has changed since their last build.
 *
 * It is a hint for a person and for the deploy, which decides by comparing inputs (C6). Marking a form can
 * never deploy or publish it. The earliest unbuilt change wins: a form that is already marked keeps its time
 * and its reason. The only writer of `stale_since` and `stale_reason` until C6 clears them after a build.
 */
class MarkFormsStale
{
    public const string TEMPLATE_IMPORT = 'template_import';

    public const string MODULE_SETTINGS = 'module_settings';

    public const string MODULE_SELECTION = 'module_selection';

    public const string MODULE_REPLACEMENT = 'module_replacement';

    public const string OWNER_QUESTIONS = 'owner_questions';

    public const string OWNER_CHOICES = 'owner_choices';

    public const string HIDDEN_CHOICES = 'hidden_choices';

    public const string OWNER_TEXT = 'owner_text';

    public const string OWNER_LANGUAGES = 'owner_languages';

    public const string DATA_MAPPING = 'data_mapping';

    /**
     * Every form of the template, except the ones named.
     *
     * @param  list<int>  $exceptFormIds
     * @return int The forms newly marked.
     */
    public function forTemplate(Template $template, string $reason, array $exceptFormIds = []): int
    {
        $forms = $template->getConnection()->table('odk_forms')
            ->where('template_id', $template->getKey())
            ->when($exceptFormIds !== [], fn (Builder $query) => $query->whereNotIn('id', $exceptFormIds));

        return $this->mark($forms, $reason);
    }

    /**
     * Every form of the owner, whatever its template.
     *
     * @return int The forms newly marked.
     */
    public function forOwner(int $ownerId, string $reason): int
    {
        return $this->mark((new Form)->getConnection()->table('odk_forms')->where('owner_id', $ownerId), $reason);
    }

    /**
     * @param  list<int>  $formIds
     * @return int The forms newly marked.
     */
    public function forForms(array $formIds, string $reason): int
    {
        $marked = 0;

        foreach (array_chunk($formIds, 5000) as $chunk) {
            $marked += $this->mark((new Form)->getConnection()->table('odk_forms')->whereIn('id', $chunk), $reason);
        }

        return $marked;
    }

    private function mark(Builder $forms, string $reason): int
    {
        // Time and reason are only ever written together, here, so one test of the time covers both. The
        // time is bound from the application clock, so a test can travel.
        return $forms->whereNull('stale_since')->update(['stale_since' => now(), 'stale_reason' => $reason]);
    }
}

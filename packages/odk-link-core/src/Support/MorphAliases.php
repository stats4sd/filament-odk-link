<?php

namespace Stats4sd\OdkLink\Core\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Models\Variable;

/**
 * The stable morph alias of every package model: its table name in the singular.
 *
 * The provider merges the map into Eloquent's morph map and never enforces it, so a host's unmapped
 * polymorphic models keep working. Host models are never added.
 */
final class MorphAliases
{
    /** @var array<string, class-string<Model>> */
    public const array MAP = [
        'odk_language' => Language::class,
        'odk_template' => Template::class,
        'odk_template_revision' => TemplateRevision::class,
        'odk_module' => Module::class,
        'odk_module_variant' => ModuleVariant::class,
        'odk_choice_list' => ChoiceList::class,
        'odk_choice' => Choice::class,
        'odk_hidden_choice' => HiddenChoice::class,
        'odk_entity_list' => EntityList::class,
        'odk_template_attachment' => TemplateAttachment::class,
        'odk_survey_row' => SurveyRow::class,
        'odk_owner_language' => OwnerLanguage::class,
        'odk_text' => Text::class,
        'odk_form' => Form::class,
        'odk_form_module' => FormModule::class,
        'odk_form_build' => FormBuild::class,
        'odk_project' => Project::class,
        'odk_app_user' => AppUser::class,
        'odk_app_user_form' => AppUserForm::class,
        'odk_operation' => Operation::class,
        'odk_submission' => Submission::class,
        'odk_submission_attachment' => SubmissionAttachment::class,
        'odk_data_table' => DataTable::class,
        'odk_data_mapping' => DataMapping::class,
        'odk_variable' => Variable::class,
        'odk_record' => Record::class,
        'odk_entity' => Entity::class,
    ];

    /** @param  class-string  $class */
    public static function has(string $class): bool
    {
        return in_array($class, self::MAP, true);
    }

    /**
     * The alias of a package model, read from the constant and not from Eloquent's map.
     *
     * @param  class-string  $class
     */
    public static function aliasFor(string $class): string
    {
        $alias = array_search($class, self::MAP, true);

        if ($alias === false) {
            throw new InvalidArgumentException("{$class} is not an ODK Link model and has no morph alias.");
        }

        return $alias;
    }
}

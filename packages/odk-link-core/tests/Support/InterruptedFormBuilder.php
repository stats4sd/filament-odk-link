<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Closure;
use Stats4sd\OdkLink\Core\Forms\Build\BuildSnapshot;
use Stats4sd\OdkLink\Core\Forms\Build\FormBuilder;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * The shipped builder, with one closure run just before the next snapshot takes its locks: the moment
 * another request can still commit a change to the form. `install()` binds it.
 */
class InterruptedFormBuilder extends FormBuilder
{
    private static ?Closure $beforeNextSnapshot = null;

    public static function install(Closure $beforeNextSnapshot): void
    {
        self::$beforeNextSnapshot = $beforeNextSnapshot;

        app()->bind(FormBuilder::class, self::class);
    }

    public function snapshot(Form $form, ?int $requestedBy): BuildSnapshot
    {
        [$before, self::$beforeNextSnapshot] = [self::$beforeNextSnapshot, null];

        if ($before !== null) {
            $before($form);
        }

        return parent::snapshot($form, $requestedBy);
    }
}

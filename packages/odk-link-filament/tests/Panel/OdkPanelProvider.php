<?php

namespace Stats4sd\OdkLink\Filament\Tests\Panel;

use Filament\Panel;
use Filament\PanelProvider;
use Stats4sd\OdkLink\Filament\OdkLinkAdmin;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\LanguageResource;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Templates\TemplateResource;

/**
 * A panel deliberately not called "admin", so tests catch route names that assume the host's panel id.
 *
 * The plugin registers no resource yet, so the panel itself registers the test-only fixtures that the
 * executed-action tests drive: LanguageResource and TemplateResource.
 */
class OdkPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('odk')
            ->path('odk')
            ->default()
            ->resources([LanguageResource::class, TemplateResource::class])
            ->plugin(OdkLinkAdmin::make());
    }
}

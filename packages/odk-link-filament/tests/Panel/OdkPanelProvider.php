<?php

namespace Stats4sd\OdkLink\Filament\Tests\Panel;

use Filament\Panel;
use Filament\PanelProvider;
use Stats4sd\OdkLink\Filament\OdkLinkAdmin;
use Stats4sd\OdkLink\Filament\Tests\Fixtures\Languages\LanguageResource;

/**
 * A panel deliberately not called "admin", so tests catch route names that assume the host's panel id.
 *
 * The plugin registers no resource yet, so the panel itself registers the test-only LanguageResource fixture
 * that the executed-action tests drive.
 */
class OdkPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('odk')
            ->path('odk')
            ->default()
            ->resources([LanguageResource::class])
            ->plugin(OdkLinkAdmin::make());
    }
}

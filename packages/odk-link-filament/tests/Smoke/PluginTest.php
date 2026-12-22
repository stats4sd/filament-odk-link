<?php

use Filament\Panel;
use Stats4sd\OdkLink\Filament\OdkLinkAdmin;

it('registers an explicit, empty set of resources, pages and widgets on the panel it is added to', function () {
    $panel = Panel::make()->id('admin')->plugin(OdkLinkAdmin::make());

    expect($panel->getResources())->toBe([])
        ->and($panel->getPages())->toBe([])
        ->and($panel->getWidgets())->toBe([])
        ->and($panel->getPlugin('stats4sd-odk-link'))->toBeInstanceOf(OdkLinkAdmin::class);
});

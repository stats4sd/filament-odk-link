<?php

namespace Stats4sd\OdkLink\Filament;

use Filament\Contracts\Plugin;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Widgets\Widget;

class OdkLinkAdmin implements Plugin
{
    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'stats4sd-odk-link';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources($this->getResources())
            ->pages($this->getPages())
            ->widgets($this->getWidgets());
    }

    public function boot(Panel $panel): void {}

    /** @return list<class-string<\Filament\Resources\Resource>> */
    protected function getResources(): array
    {
        return [];
    }

    /** @return list<class-string<Page>> */
    protected function getPages(): array
    {
        return [];
    }

    /** @return list<class-string<Widget>> */
    protected function getWidgets(): array
    {
        return [];
    }
}

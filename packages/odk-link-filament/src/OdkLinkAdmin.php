<?php

namespace Stats4sd\OdkLink\Filament;

use Filament\Contracts\Plugin;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Widgets\Widget;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;

class OdkLinkAdmin implements Plugin
{
    /** @var class-string<OdkLinkAuthorizer>|null */
    protected ?string $authorizer = null;

    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'stats4sd-odk-link';
    }

    /**
     * A convenience for `odk-link.contracts.authorizer`: binds the host's authoriser in the container, for
     * every caller of the core and not only for this panel. The plugin itself never decides access.
     * The class is checked here, because a mistyped name must not fall back to another authoriser.
     */
    public function authorizer(string $authorizer): static
    {
        if (! class_exists($authorizer) || ! is_a($authorizer, OdkLinkAuthorizer::class, true)) {
            throw new InvalidArgumentException("[{$authorizer}] must be a class implementing " . OdkLinkAuthorizer::class . '.');
        }

        $this->authorizer = $authorizer;

        return $this;
    }

    public function register(Panel $panel): void
    {
        if ($this->authorizer !== null) {
            app()->bind(OdkLinkAuthorizer::class, $this->authorizer);
        }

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

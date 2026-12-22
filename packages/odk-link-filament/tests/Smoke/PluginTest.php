<?php

use Filament\Panel;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\AccessRequest;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Authorization\DenyAllAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Filament\OdkLinkAdmin;
use Stats4sd\OdkLink\Filament\Tests\Models\User;

it('registers an explicit, empty set of resources, pages and widgets on the panel it is added to', function () {
    $panel = Panel::make()->id('admin')->plugin(OdkLinkAdmin::make());

    expect($panel->getResources())->toBe([])
        ->and($panel->getPages())->toBe([])
        ->and($panel->getWidgets())->toBe([])
        ->and($panel->getPlugin('stats4sd-odk-link'))->toBeInstanceOf(OdkLinkAdmin::class);
});

it('denies everything until the host names an authoriser', function () {
    Panel::make()->id('admin')->plugin(OdkLinkAdmin::make());

    expect(app(OdkLinkAuthorizer::class))->toBeInstanceOf(DenyAllAuthorizer::class);
});

it('binds the host\'s authoriser for every caller of the core, as the config key does', function () {
    $user = User::create(['name' => 'Wanjiru', 'email' => 'wanjiru@example.test', 'password' => 'secret']);

    Panel::make()->id('admin')->plugin(OdkLinkAdmin::make()->authorizer(AllowsViewsOnly::class));

    expect(app(OdkLinkAuthorizer::class))->toBeInstanceOf(AllowsViewsOnly::class)
        ->and(app(AccessGate::class)->allows(Actor::user($user), Ability::TemplatesManage, Access::View))->toBeTrue()
        ->and(app(AccessGate::class)->allows(Actor::user($user), Ability::TemplatesManage, Access::Change))->toBeFalse();
});

it('refuses an authoriser that does not implement the contract', function () {
    expect(fn () => OdkLinkAdmin::make()->authorizer(stdClass::class))->toThrow(InvalidArgumentException::class, OdkLinkAuthorizer::class);
});

class AllowsViewsOnly implements OdkLinkAuthorizer
{
    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        return $actor !== null && $request->access === Access::View;
    }
}

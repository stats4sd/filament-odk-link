<?php

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

it('declares exactly the three owner methods a host must implement', function () {
    $methods = collect((new ReflectionClass(FormOwner::class))->getMethods())
        ->mapWithKeys(fn (ReflectionMethod $method) => [$method->getName() => (string) $method->getReturnType()])
        ->all();

    expect($methods)->toBe([
        'isActiveOwner' => 'bool',
        'receivesTemplate' => 'bool',
        'ownerName' => 'string',
    ]);
});

it('accepts a host model that implements the contract with no package trait', function () {
    $team = Team::factory()->create(['name' => 'Soil Survey Team']);

    expect(app(ConfiguredModels::class)->formOwnerClass())->toBe(Team::class)
        ->and($team)->toBeInstanceOf(Model::class)
        ->and(class_uses_recursive($team))->not->toHaveKey('Stats4sd\\OdkLink\\Core\\Models\\OdkLink\\Traits\\HasXlsforms')
        ->and($team->isActiveOwner())->toBeTrue()
        ->and($team->receivesTemplate(new Template))->toBeTrue()
        ->and($team->ownerName())->toBe('Soil Survey Team');
});

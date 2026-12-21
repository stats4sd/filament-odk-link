<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Events\MediaHasBeenAddedEvent;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\NotificationRecipients;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;

class OtherFormOwner extends Model implements FormOwner
{
    public function isActiveOwner(): bool
    {
        return true;
    }

    public function receivesTemplate(Template $template): bool
    {
        return true;
    }

    public function ownerName(): string
    {
        return 'Other owner';
    }
}

class IncompatibleImporter extends Authenticatable {}

class SameTeamTable extends Model
{
    protected $table = 'teams';
}

class RegistryNeedsArgument extends Model
{
    public function __construct(string $required) {}
}

class RecipientDependency
{
    public function users(): Collection
    {
        return collect([(new User)->forceFill(['id' => 7])]);
    }
}

class InjectedRecipients implements AdministratorResolver
{
    public function __construct(private RecipientDependency $dependency) {}

    public function administrators(): Collection
    {
        return $this->dependency->users();
    }
}

it('validates configured models and rejects incompatible actors', function () {
    expect(app(ConfiguredModels::class)->formOwnerClass())->toBe(Team::class)
        ->and(app(ConfiguredModels::class)->userClass())->toBe(User::class);
    expect(fn () => app(ConfiguredModels::class)->validateUser(new Team))->toThrow(InvalidArgumentException::class, 'models.user_model');
    config()->set('odk-link.models.form_owner', SameTeamTable::class);
    expect(fn () => app(ConfiguredModels::class)->formOwnerClass())->toThrow(InvalidArgumentException::class, 'FormOwner');
});

it('validates an owner instance against the configured class', function () {
    $models = app(ConfiguredModels::class);
    $team = new Team;

    expect($models->validateOwner($team))->toBe($team)
        ->and($models->validateOwner(null))->toBeNull();
    expect(fn () => $models->validateOwner((new OtherFormOwner)->forceFill(['id' => 1])))->toThrow(InvalidArgumentException::class, Team::class);
});

it('rejects a configured submission processor that does not implement the contract', function () {
    config()->set('odk-link.contracts.submission_processor', stdClass::class);

    expect(fn () => app(SubmissionProcessor::class))->toThrow(InvalidArgumentException::class, 'odk-link.contracts.submission_processor');
});

it('rejects legacy callback settings instead of silently skipping host logic', function (string $legacy, array $value) {
    config()->set("odk-link.submission.{$legacy}", $value);

    expect(fn () => HostConfiguration::assertValid())
        ->toThrow(HostNotConfigured::class, "[config.legacy.submission.{$legacy}] Remove odk-link.submission.{$legacy} from config/odk-link.php");
})->with([
    ['process_method', ['class' => 'LegacyProcessor', 'method' => 'run']],
    ['process_method', ['class' => 'LegacyProcessor', 'method' => null]],
    ['foreign_key_process_method', ['class' => null, 'method' => 'run']],
]);

it('resolves configured service dependencies and rejects invalid explicit classes', function () {
    config()->set('odk-link.contracts.administrators', InjectedRecipients::class);
    expect(app(NotificationRecipients::class)->administrators()->sole()->id)->toBe(7);
    config()->set('odk-link.contracts.administrators', Team::class);
    expect(fn () => app(AdministratorResolver::class))->toThrow(InvalidArgumentException::class, 'contracts.administrators');
});

it('validates and deduplicates recipients while preserving actor precedence', function () {
    $user = (new User)->forceFill(['id' => 2]);
    $recipients = app(NotificationRecipients::class);
    expect($recipients->validate(collect([$user, clone $user])))->toHaveCount(1);
    app()->instance(AdministratorResolver::class, new class implements AdministratorResolver
    {
        public function administrators(): Collection
        {
            throw new RuntimeException('Must not resolve administrators for an actor');
        }
    });
    expect($recipients->forActor($user)->sole())->toBe($user);
    expect(fn () => $recipients->validate(collect([new Team])))->toThrow(InvalidArgumentException::class, 'models.user_model');
});

it('records the configured platform user as the media importer', function () {
    $importer = new User;

    $explicit = new MediaHasBeenAddedEvent(new Media, $importer);

    $this->actingAs($importer);
    $fromAuth = new MediaHasBeenAddedEvent(new Media);

    expect($explicit->importedBy)->toBe($importer)
        ->and($fromAuth->importedBy)->toBe($importer);
})->skip(restoreIn('C3', 'F14', 'MediaHasBeenAddedEvent was removed; the C3 import action records the importer, who must be the configured platform user'));

it('rejects a logged-in importer that is not the configured platform user', function () {
    $this->actingAs(new IncompatibleImporter);

    expect(fn () => new MediaHasBeenAddedEvent(new Media))->toThrow(InvalidArgumentException::class, 'models.user_model');
})->skip(restoreIn('C3', 'F14', 'MediaHasBeenAddedEvent was removed; the C3 import action records the importer, who must be the configured platform user'));

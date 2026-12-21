<?php

use Filament\Facades\Filament;
use Filament\Notifications\BroadcastNotification;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Events\DatabaseNotificationsSent;
use Filament\Panel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Support\CurrentOwner;
use Stats4sd\OdkLink\Core\Support\NullOperationNotifier;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Support\OperationNotifications;
use Stats4sd\OdkLink\Filament\OdkLinkFilamentServiceProvider;
use Stats4sd\OdkLink\Filament\Support\FilamentOperationNotifier;
use Stats4sd\OdkLink\Filament\Tests\Models\Team;
use Stats4sd\OdkLink\Filament\Tests\Models\User;

it('provides the lazy Filament notifier default in workers and respects an explicit override', function () {
    expect(app(OperationNotifier::class))->toBeInstanceOf(FilamentOperationNotifier::class);
    config()->set('odk-link.contracts.operation_notifier', NullOperationNotifier::class);
    expect(app(OperationNotifier::class))->toBeInstanceOf(NullOperationNotifier::class);
});

it('reads each selected tenant afresh and rejects incompatible selected tenants', function () {
    Filament::setCurrentPanel(Panel::make()->id('team')->tenant(Team::class));
    $first = Team::createQuietly(['name' => 'First']);
    $second = Team::createQuietly(['name' => 'Second']);
    $owner = app(CurrentOwner::class);
    Filament::setTenant($first, isQuiet: true);
    expect($owner->current()->is($first))->toBeTrue();
    Filament::setTenant($second, isQuiet: true);
    expect($owner->current()->is($second))->toBeTrue();
    Filament::setTenant(null, isQuiet: true);
    expect($owner->current())->toBeNull();
    Filament::setTenant(new User, isQuiet: true);
    expect(fn () => $owner->current())->toThrow(InvalidArgumentException::class, 'models.form_owner');
})->skip(retireWithApproval('P4', 'FilamentCurrentOwnerResolver is removed: the core has no ambient tenant; 7b passes the owner explicitly'));

it('renders a success broadcast with no database notification', function () {
    Notification::fake();
    $user = (new User)->forceFill(['id' => 1]);
    app(OperationNotifications::class)->send(new OperationNotification(title: 'Ready', body: 'Ready to test', severity: 'success', id: 'ready'), collect([$user]));
    Notification::assertSentTo($user, BroadcastNotification::class, fn ($message) => $message->data['id'] === 'ready' && $message->data['title'] === 'Ready' && $message->data['status'] === 'success');
    Notification::assertNotSentTo($user, DatabaseNotification::class);
});

it('renders durable failure HTML with the view action and database refresh event', function () {
    Notification::fake();
    Event::fake([DatabaseNotificationsSent::class]);
    $user = (new User)->forceFill(['id' => 1]);
    app(OperationNotifications::class)->send(new OperationNotification(
        title: 'Failed',
        body: new HtmlString('Details<br/>Failure'),
        severity: 'danger',
        id: 'failed',
        persistent: true,
        database: true,
        actionUrl: 'https://example.test/forms/1',
    ), collect([$user, clone $user]));
    Notification::assertSentToTimes($user, DatabaseNotification::class, 1);
    Notification::assertSentToTimes($user, BroadcastNotification::class, 1);
    Notification::assertSentTo($user, DatabaseNotification::class, function ($message) {
        expect($message->data['body'])->toBe('Details<br/>Failure')
            ->and($message->data['actions'][0]['name'])->toBe('view')
            ->and($message->data['actions'][0]['url'])->toBe('https://example.test/forms/1')
            ->and($message->data['duration'])->toBe('persistent');

        return true;
    });
    Event::assertDispatchedTimes(DatabaseNotificationsSent::class, 1);
});

it('escapes the labels of an operation failure, which a user wrote, and keeps the operation it is about', function () {
    Notification::fake();
    $user = (new User)->forceFill(['id' => 1]);
    $failure = new OperationNotification(
        title: 'Template import failed',
        body: 'Something went wrong. Item: Baseline <img src=x onerror=alert(1)>. Owner: Kenya & Uganda. Operation #41.',
        severity: 'danger',
        id: 'odk-link-operation-41-failed',
        persistent: true,
        database: true,
        operationId: 41,
        subjectLabel: 'Baseline <img src=x onerror=alert(1)>',
        ownerName: 'Kenya & Uganda',
    );

    app(OperationNotifications::class)->send($failure, collect([$user]));

    expect($failure->operationId)->toBe(41);
    Notification::assertSentTo($user, DatabaseNotification::class, function ($message) {
        expect($message->data['body'])->toBe('Something went wrong. Item: Baseline &lt;img src=x onerror=alert(1)&gt;. Owner: Kenya &amp; Uganda. Operation #41.')
            ->and($message->data['title'])->toBe('Template import failed')
            ->and($message->data['status'])->toBe('danger');

        return true;
    });
});

it('ignores a retained tenant when switching to an administrative panel', function () {
    $team = Team::createQuietly(['name' => 'Tenant']);
    Filament::setCurrentPanel(Panel::make()->id('team')->tenant(Team::class));
    Filament::setTenant($team, isQuiet: true);
    expect(app(CurrentOwner::class)->current()->is($team))->toBeTrue();
    Filament::setCurrentPanel(Panel::make()->id('admin'));
    expect(app(CurrentOwner::class)->current())->toBeNull();
})->skip(retireWithApproval('P4', 'FilamentCurrentOwnerResolver is removed: the core has no ambient tenant; 7b passes the owner explicitly'));

it('registers the core provider and its console command once when both providers are registered again', function () {
    app()->register(OdkLinkCoreServiceProvider::class);
    app()->register(OdkLinkFilamentServiceProvider::class);

    expect(Artisan::all())->toHaveKey('odk-link:install')
        ->and(app()->getProviders(OdkLinkCoreServiceProvider::class))->toHaveCount(1)
        ->and(app()->getProviders(OdkLinkFilamentServiceProvider::class))->toHaveCount(1);
});

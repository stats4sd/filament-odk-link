<?php

/**
 * U31, U5: the two things C2c gives a host, seen from this app. A failed operation reaches the seeded
 * administrators through the app's own wiring (ReferenceAdministrators and the Filament notifier) with a
 * message that is safe to show, and a team that owns ODK Link rows cannot be deleted.
 */

use App\Models\Team;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;

use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;

it('tells the seeded administrators about a failed operation, with a message that is safe to show', function () {
    $this->seed(DatabaseSeeder::class);
    Notification::fake();
    $administrators = User::role('Super Admin', 'web')->get();
    $template = Template::factory()->create(['title' => 'Baseline <script>survey</script>']);
    $operations = app(Operations::class);

    $operation = $operations->start(OperationType::TemplateImport, $template, Actor::system('reference test'));
    $operations->fail(
        $operations->claim($operation->id),
        new OperationFailure('unexpected', exception: new RuntimeException('SQLSTATE[42S02] at /var/www/app/Imports/Workbook.php:88')),
    );

    expect($administrators)->not->toBeEmpty()
        ->and($operation->fresh()->status)->toBe(OperationStatus::Failed)
        ->and($operation->fresh()->notified_at)->not->toBeNull();

    Notification::assertSentTimes(DatabaseNotification::class, $administrators->count());
    Notification::assertSentTo($administrators, DatabaseNotification::class, function (DatabaseNotification $notification) use ($operation) {
        expect($notification->data['title'])->toBe('Template import failed')
            ->and($notification->data['body'])->toBe("Something went wrong. The details have been recorded for an administrator. Item: Baseline &lt;script&gt;survey&lt;/script&gt;. Operation #{$operation->id}.")
            ->and($notification->data['status'])->toBe('danger');

        return true;
    });
});

it('refuses to delete a team that owns ODK Link rows, and deletes one that owns none', function () {
    $team = Team::factory()->create(['name' => 'Kenya Team']);
    $form = Form::factory()->ownedBy($team)->create();
    $empty = Team::factory()->create();

    expect(fn () => $team->delete())->toThrow(
        fn (DeletionRefused $refusal) => expect($refusal->blockerCodes())->toBe(['owner_content_exists']),
    );

    assertModelExists($team);
    assertModelExists($form);
    expect(Operation::query()->count())->toBe(0);

    $empty->delete();

    assertModelMissing($empty);
});

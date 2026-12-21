<?php

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;

/* The expiry sweeper: `odk-link:close-expired-operations`, scheduled by the provider. */

/** @return list<ScheduledEvent> */
function scheduledSweeps(): array
{
    app()->forgetInstance(Schedule::class);

    return array_values(array_filter(
        app(Schedule::class)->events(),
        fn (ScheduledEvent $event) => str_contains((string) $event->command, 'odk-link:close-expired-operations'),
    ));
}

it('closes the expired operations and says how many', function () {
    $expired = Operation::factory()->expired()->create();
    $live = Operation::factory()->queued()->create();

    $this->artisan('odk-link:close-expired-operations')
        ->expectsOutputToContain('Closed 1 expired operation.')
        ->assertSuccessful();

    expect($expired->fresh()->status)->toBe(OperationStatus::Failed)
        ->and($expired->fresh()->failure_code)->toBe('timed_out')
        ->and($live->fresh()->status)->toBe(OperationStatus::Queued);
});

it('refuses to run on a host that is not configured', function () {
    config()->set('odk-link.models.form_owner', null);

    expect(fn () => $this->artisan('odk-link:close-expired-operations')->run())->toThrow(HostNotConfigured::class);
});

it('is scheduled every minute without overlapping', function () {
    $sweeps = scheduledSweeps();

    expect($sweeps)->toHaveCount(1)
        ->and($sweeps[0]->expression)->toBe('* * * * *')
        ->and($sweeps[0]->withoutOverlapping)->toBeTrue();
});

it('is not scheduled when the host switches the schedule off', function () {
    config()->set('odk-link.operations.close_expired_schedule', false);

    expect(scheduledSweeps())->toBe([]);
});

it('is scheduled when the published config predates the operations block', function () {
    config()->offsetUnset('odk-link.operations');

    expect(scheduledSweeps())->toHaveCount(1);
});

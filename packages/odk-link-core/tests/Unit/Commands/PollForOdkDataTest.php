<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Jobs\PullSubmissionsFromXlsform;

function arrangePollForOdkData(object $test): void
{
    Queue::fake();

    $teamId = DB::table('teams')->insertGetId([
        'name' => 'Test Team',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $templateId = DB::table('xlsform_templates')->insertGetId([
        'title' => 'Survey',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $test->teamId = $teamId;
    $test->templateId = $templateId;
}

it('dispatches PullSubmissionsFromXlsform for every active xlsform', function () {
    arrangePollForOdkData($this);
    $activeId = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $this->templateId,
        'owner_id' => $this->teamId,
        'is_active' => 1,
        'title' => 'Active Survey',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Reset fake so only the artisan command's dispatches count.
    Queue::fake();

    $this->artisan('odk:poll-for-odk-data')->assertSuccessful();

    Queue::assertPushed(PullSubmissionsFromXlsform::class, 1);
    Queue::assertPushed(
        PullSubmissionsFromXlsform::class,
        fn ($job) => $job->xlsform->id === $activeId
    );
})->skip(restoreIn('C9', 'P21 / L94', 'odk:poll-for-odk-data was removed; only active forms are pulled'));

it('does not dispatch PullSubmissionsFromXlsform for inactive xlsforms', function () {
    arrangePollForOdkData($this);
    DB::table('xlsforms')->insert([
        'xlsform_template_id' => $this->templateId,
        'owner_id' => $this->teamId,
        'is_active' => 0,
        'title' => 'Inactive Survey',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Queue::fake();

    $this->artisan('odk:poll-for-odk-data')->assertSuccessful();

    Queue::assertNothingPushed();
})->skip(restoreIn('C9', 'P21 / L94', 'odk:poll-for-odk-data was removed; only active forms are pulled'));

it('dispatches jobs only for active forms when both exist', function () {
    arrangePollForOdkData($this);
    $activeId = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $this->templateId,
        'owner_id' => $this->teamId,
        'is_active' => 1,
        'title' => 'Active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('xlsforms')->insert([
        'xlsform_template_id' => $this->templateId,
        'owner_id' => $this->teamId,
        'is_active' => 0,
        'title' => 'Inactive',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Queue::fake();

    $this->artisan('odk:poll-for-odk-data')->assertSuccessful();

    Queue::assertPushed(PullSubmissionsFromXlsform::class, 1);
    Queue::assertPushed(
        PullSubmissionsFromXlsform::class,
        fn ($job) => $job->xlsform->id === $activeId
    );
})->skip(restoreIn('C9', 'P21 / L94', 'odk:poll-for-odk-data was removed; only active forms are pulled'));

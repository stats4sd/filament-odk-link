<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Submission;

/*
 * ODK Central sends UTC times to the millisecond. A host whose app.timezone is not UTC must read back the
 * instant it stored.
 */

function useApplicationTimezone(string $timezone): void
{
    config()->set('app.timezone', $timezone);
    date_default_timezone_set($timezone);
}

afterEach(function () {
    date_default_timezone_set('UTC');
});

it('reads back the instant and the milliseconds Central sent when the application is not on UTC', function () {
    useApplicationTimezone('Africa/Nairobi');

    $submission = Submission::factory()->create([
        'submitted_at' => '2026-03-01T10:15:30.123Z',
        'central_updated_at' => Carbon::parse('2026-03-02T23:59:59.987Z'),
    ]);

    expect($submission->fresh())
        ->submitted_at->toIso8601ZuluString('millisecond')->toBe('2026-03-01T10:15:30.123Z')
        ->central_updated_at->toIso8601ZuluString('millisecond')->toBe('2026-03-02T23:59:59.987Z');
});

it('stores Central times in the application time zone like every other date of the host', function () {
    useApplicationTimezone('Africa/Nairobi');

    $submission = Submission::factory()->create(['submitted_at' => '2026-03-01T10:15:30.123Z']);

    expect(DB::table('odk_submissions')->where('id', $submission->getKey())->value('submitted_at'))->toBe('2026-03-01 13:15:30.123');
});

it('reads a Central time without an offset as UTC', function () {
    useApplicationTimezone('Africa/Nairobi');

    $submission = Submission::factory()->create(['submitted_at' => '2026-03-01 10:15:30.123']);

    expect($submission->fresh()->submitted_at->toIso8601ZuluString('millisecond'))->toBe('2026-03-01T10:15:30.123Z');
});

it('keeps an empty Central update time empty', function () {
    $submission = Submission::factory()->create(['central_updated_at' => null]);

    expect($submission->fresh()->central_updated_at)->toBeNull();
});

it('still reads its own second-precision timestamps', function () {
    $submission = Submission::factory()->create();

    expect($submission->fresh()->created_at)->toBeInstanceOf(Carbon::class);
});

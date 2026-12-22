<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\Redactor;

/*
 * U31: what an operation stores and what the package logs carries no secret and no server detail. The
 * strings are the shapes the round-two review found in notifications.
 */

beforeEach(function () {
    config()->set('odk-link.odk.username', 'platform@odk.example.org');
    config()->set('odk-link.odk.password', 'S3cr3t!pass/word');
    config()->set('database.connections.' . config('database.default') . '.host', 'db-prod-7.internal.example.org');
    config()->set('database.connections.' . config('database.default') . '.database', 'groundswell_production');
    config()->set('database.connections.' . config('database.default') . '.username', 'groundswell_app');
});

it('removes a secret or server detail from realistic text', function (string $text, string $expected) {
    expect(app(Redactor::class)->redact($text))->toBe($expected);
})->with([
    'the Central password' => [
        'cURL error 28 while posting {"email":"x","password":"S3cr3t!pass/word"} to /v1/sessions',
        'cURL error 28 while posting {"email":"x","password":"[redacted]"} to /v1/sessions',
    ],
    'the Central username' => [
        'Could not authenticate platform@odk.example.org: 401.2',
        'Could not authenticate [redacted]: 401.2',
    ],
    'a bearer token' => [
        'GET /v1/projects/4/forms failed. Headers: Authorization: Bearer h6x!Rv$9qKp0aZ~bT_c-12; Accept: application/json',
        'GET /v1/projects/4/forms failed. Headers: Authorization: Bearer [redacted]; Accept: application/json',
    ],
    'an app-user token in a key URL' => [
        'Client error: `GET https://odk.example.org/v1/key/Kd7$PqRs1Tuv2WxYz/projects/4/forms/household/draft` resulted in a 403',
        'Client error: `GET https://odk.example.org/v1/key/[redacted]/projects/4/forms/household/draft` resulted in a 403',
    ],
    'an app-user token in a query string' => [
        'https://odk.example.org/v1/projects/4/forms/household/draft?st=Kd7PqRs1Tuv2WxYz&x=1',
        'https://odk.example.org/v1/projects/4/forms/household/draft?st=[redacted]&x=1',
    ],
    'a draft token in a test URL' => [
        'Server error: `POST https://odk.example.org/v1/test/Dr4ftT0ken$PqRs1Tuv2WxYz/projects/4/forms/household/draft/submission` resulted in a 500',
        'Server error: `POST https://odk.example.org/v1/test/[redacted]/projects/4/forms/household/draft/submission` resulted in a 500',
    ],
    'the database host, name and user' => [
        "SQLSTATE[HY000] [1045] Access denied for user 'groundswell_app'@'db-prod-7.internal.example.org' (using password: YES) on groundswell_production",
        "SQLSTATE[HY000] [1045] Access denied for user '[database]'@'[database]' (using password: YES) on [database]",
    ],
    'the SQL and bindings Laravel appends to a query error' => [
        'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry (Connection: mysql, SQL: insert into `odk_app_users` (`token`) values (Kd7PqRs1Tuv2WxYz))',
        'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry (SQL removed)',
    ],
    'nothing, in text that holds nothing to hide' => [
        'The workbook has no survey sheet.',
        'The workbook has no survey sheet.',
    ],
]);

it('replaces the application path', function () {
    $text = 'file_get_contents(' . base_path('storage/app/private/12/survey.xlsx') . '): Failed to open stream';

    expect(app(Redactor::class)->redact($text))->toBe('file_get_contents([app]/storage/app/private/12/survey.xlsx): Failed to open stream');
});

it('replaces further secrets in scope, such as the app-user tokens a job works with', function () {
    $redactor = app(Redactor::class)->withSecrets('Kd7PqRs1Tuv2WxYz', 'Zz9Yy8Xx7');

    expect($redactor->redact('Assigned token Kd7PqRs1Tuv2WxYz, revoked Zz9Yy8Xx7.'))->toBe('Assigned token [redacted], revoked [redacted].')
        ->and(app(Redactor::class)->redact('Token Kd7PqRs1Tuv2WxYz'))->toBe('Token Kd7PqRs1Tuv2WxYz');
});

it('truncates to 2,000 characters', function () {
    expect(mb_strlen(app(Redactor::class)->redact(str_repeat('é', 5000))))->toBe(2000);
});

it('reduces a query exception to its SQLSTATE and driver code', function () {
    try {
        DB::table('odk_languages')->insert(['tag' => 'fr', 'name' => 'S3cr3t!pass/word']);
        DB::table('odk_languages')->insert(['tag' => 'fr', 'name' => 'S3cr3t!pass/word']);
    } catch (QueryException $exception) {
        expect($exception->getMessage())->toContain('odk_languages')
            ->and(app(Redactor::class)->exception($exception))->toBe('SQLSTATE[23000] driver code 1062');

        return;
    }

    $this->fail('The duplicate insert was expected to throw.');
});

it('redacts the message of any other exception', function () {
    expect(app(Redactor::class)->exception(new RuntimeException('Login as platform@odk.example.org failed')))->toBe('Login as [redacted] failed');
});

it('builds the stored error entry with a redacted detail and Central message', function () {
    $failure = new OperationFailure(
        'unexpected',
        ['form' => 'Household'],
        new RuntimeException('Bearer abc.def.ghi rejected for platform@odk.example.org'),
        ['status' => 401, 'code' => '401.2', 'message' => 'Could not authenticate with the provided credentials for platform@odk.example.org.'],
    );

    expect($failure->toErrorEntry(app(Redactor::class)))->toBe([
        'code' => 'unexpected',
        'params' => ['form' => 'Household'],
        'central' => ['status' => 401, 'code' => '401.2', 'message' => 'Could not authenticate with the provided credentials for [redacted].'],
        'exception_class' => RuntimeException::class,
        'detail' => 'Bearer [redacted] rejected for [redacted]',
    ]);
});

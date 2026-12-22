<?php

namespace Stats4sd\OdkLink\Core\Host;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Central\ProjectsEndpoint;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Operations\OperationJob;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * The database and services half of host validation, run by `odk-link:check` and never at boot.
 *
 * The named constructors are public so a runtime action can throw MissingPrecondition with the same code
 * and message the check prints.
 */
final class HostEnvironment
{
    /** @return list<Precondition> */
    public static function problems(): array
    {
        return [
            ...self::hostTableProblems(),
            ...self::mediaTableProblems(),
            ...self::packageTableProblems(),
            ...self::centralProblems(),
            ...self::queueProblems(),
            ...self::mediaDiskProblems(),
        ];
    }

    public static function hostTableMissing(string $role, string $table): Precondition
    {
        return Precondition::error("tables.{$role}", "The {$role} table [{$table}] does not exist.");
    }

    public static function noLanguages(): Precondition
    {
        return Precondition::error('languages.none', 'No languages are installed. Run: php artisan odk-link:install-languages');
    }

    public static function centralUrlMissing(): Precondition
    {
        return Precondition::warning('central.url', 'ODK_URL is not set. Template checks, deploys and pulls will be refused until it is.');
    }

    public static function centralCredentialsMissing(): Precondition
    {
        return Precondition::warning('central.credentials', 'ODK_USERNAME or ODK_PASSWORD is not set. Template checks, deploys and pulls will be refused until both are.');
    }

    public static function platformProjectMissing(int $projectId): Precondition
    {
        return Precondition::error('central.platform_project', "ODK_PLATFORM_PROJECT_ID is {$projectId}, and the platform's account finds no such project on ODK Central. Set it to a project that exists, or remove it to have one created.");
    }

    public static function platformProjectInUse(int $projectId): Precondition
    {
        return Precondition::error('central.platform_project', "ODK_PLATFORM_PROJECT_ID is {$projectId}, which is already the project of an owner. Set it to a project nothing else uses, or remove it to have one created.");
    }

    public static function centralSignInFailed(string $failure): Precondition
    {
        return Precondition::warning('central.sign_in', "ODK Central could not be used with the platform's account ({$failure}). Template checks, deploys and pulls will fail until it can.");
    }

    /** @return list<Precondition> */
    private static function hostTableProblems(): array
    {
        $problems = [];

        foreach (['owner' => 'form_owner', 'user' => 'user_model'] as $role => $key) {
            $class = config("odk-link.models.{$key}");

            // A class that is not a model is a static problem, already reported by HostConfiguration.
            if (! HostConfiguration::isConcreteModel($class)) {
                continue;
            }

            $model = new $class;

            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                $problems[] = self::hostTableMissing($role, $model->getTable());
            }
        }

        return $problems;
    }

    /** @return list<Precondition> */
    private static function mediaTableProblems(): array
    {
        $mediaClass = config('media-library.media_model', Media::class);
        $media = new $mediaClass;

        if ($media->getConnection()->getSchemaBuilder()->hasTable($media->getTable())) {
            return [];
        }

        return [Precondition::error('tables.media', 'The media table is missing. Run: php artisan vendor:publish --tag=medialibrary-migrations && php artisan migrate')];
    }

    /** @return list<Precondition> */
    private static function packageTableProblems(): array
    {
        $schema = (new Language)->getConnection()->getSchemaBuilder();
        $missing = [];

        foreach (MorphAliases::MAP as $class) {
            $table = (new $class)->getTable();

            if (! $schema->hasTable($table)) {
                $missing[] = $table;
            }
        }

        if ($missing !== []) {
            return [Precondition::error('tables.odk', 'ODK Link tables are missing: ' . implode(', ', $missing) . '. Run: php artisan vendor:publish --tag=odk-link-migrations && php artisan migrate')];
        }

        return Language::query()->exists() ? [] : [self::noLanguages()];
    }

    /** @return list<Precondition> */
    private static function centralProblems(): array
    {
        $problems = [];

        if (blank(config('odk-link.odk.url'))) {
            $problems[] = self::centralUrlMissing();
        }

        if (blank(config('odk-link.odk.username')) || blank(config('odk-link.odk.password'))) {
            $problems[] = self::centralCredentialsMissing();
        }

        $connection = CentralConnection::fromConfig();

        return $connection === null ? $problems : [...$problems, ...self::centralAccountProblems($connection)];
    }

    /**
     * The two checks that ask ODK Central: one sign-in with the configured account, never a cached session,
     * and one read of the configured platform project.
     *
     * @return list<Precondition>
     */
    private static function centralAccountProblems(CentralConnection $connection): array
    {
        $sessions = app(CentralSessions::class);
        $projectId = config('odk-link.odk.platform_project_id');

        try {
            $sessions->forget($connection);
            $sessions->token($connection);

            if (! is_numeric($projectId) || (int) $projectId <= 0) {
                return [];
            }

            return app(ProjectsEndpoint::class)->find((int) $projectId) === null
                ? [self::platformProjectMissing((int) $projectId)]
                : [];
        } catch (CentralRequestFailed $failed) {
            return [self::centralSignInFailed($failed->failure->value)];
        }
    }

    public static function queueRetryAfterTooLow(string $connection, int $retryAfter, int $timeout): Precondition
    {
        return Precondition::warning('queue.retry_after', "The queue connection [{$connection}] hands a job to another worker after {$retryAfter} seconds, but an ODK Link operation may run for {$timeout}. Set its retry_after above {$timeout}, for example " . ($timeout + 120) . '.');
    }

    public static function queueRetryAfterUnknown(string $connection, int $timeout): Precondition
    {
        return Precondition::warning('queue.retry_after_unknown', "The queue connection [{$connection}] has no retry_after setting, so this check cannot tell when it hands a job to another worker. An ODK Link operation may run for {$timeout} seconds: check by hand that the connection waits longer than that (on SQS, the queue's visibility timeout).");
    }

    /**
     * The connection operation jobs are sent to: sync runs inside the request, and any other must not hand
     * a running job to a second worker.
     *
     * @return list<Precondition>
     */
    private static function queueProblems(): array
    {
        $connection = config('odk-link.operations.connection') ?? config('queue.default');
        $connection = is_string($connection) ? $connection : '';
        $settings = config("queue.connections.{$connection}");
        $settings = is_array($settings) ? $settings : [];

        if (($settings['driver'] ?? null) === 'sync') {
            return [Precondition::warning('queue.sync', 'The queue connection is sync. Operations will run inside the request.')];
        }

        $timeout = OperationJob::timeoutSeconds();

        if (! array_key_exists('retry_after', $settings)) {
            return [self::queueRetryAfterUnknown($connection, $timeout)];
        }

        $retryAfter = (int) $settings['retry_after'];

        return $retryAfter <= $timeout ? [self::queueRetryAfterTooLow($connection, $retryAfter, $timeout)] : [];
    }

    /** @return list<Precondition> */
    private static function mediaDiskProblems(): array
    {
        if (config('media-library.disk_name') !== 'public') {
            return [];
        }

        $disk = config('odk-link.storage.disk');

        return [Precondition::warning('storage.media_default_public', 'The media library\'s default disk is public. ODK Link stores its own files on [' . (is_string($disk) ? $disk : get_debug_type($disk)) . '] regardless.')];
    }
}

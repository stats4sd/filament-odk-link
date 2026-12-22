<?php

namespace Stats4sd\OdkLink\Core\Central;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Throwable;

/**
 * The platform's session on ODK Central, one per server and account, shared by every worker through the
 * cache. The token is stored encrypted and is never read for another server or another account.
 *
 * It keeps no state of its own. Signing in takes no lock: two processes that sign in together each get a
 * valid token and the last one cached is used from then on.
 */
class CentralSessions
{
    private const string Path = '/sessions';

    private const int MinutesBeforeExpiry = 5;

    private const int HoursWithoutExpiry = 12;

    public function __construct(private Redactor $redactor) {}

    /** @throws CentralRequestFailed when ODK Central cannot be reached or refuses the account */
    public function token(CentralConnection $connection): string
    {
        return $this->cached($connection) ?? $this->signIn($connection);
    }

    /**
     * Called after a 401. Signs in, unless another process has already replaced the refused token: ten
     * workers that hit one dropped session then open one or two sessions, not ten.
     *
     * @throws CentralRequestFailed
     */
    public function renew(CentralConnection $connection, #[SensitiveParameter] string $refused): string
    {
        $cached = $this->cached($connection);

        if ($cached !== null && ! hash_equals($cached, $refused)) {
            return $cached;
        }

        return $this->signIn($connection);
    }

    public function forget(CentralConnection $connection): void
    {
        Cache::forget($this->cacheKey($connection));
    }

    public function cacheKey(CentralConnection $connection): string
    {
        return "odk-link:central:session:{$connection->key()}";
    }

    private function cached(CentralConnection $connection): ?string
    {
        $stored = Cache::get($this->cacheKey($connection));

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            // Written under another application key: of no use, and replaced by the next sign-in.
            return null;
        }
    }

    /**
     * `POST /sessions`, the one write that may be repeated: a second session changes nothing on ODK Central
     * and expires by itself. A 401 here is final.
     */
    private function signIn(CentralConnection $connection): string
    {
        $timeouts = CentralTimeouts::fromConfig();
        $redactor = $this->redactor->withSecrets($connection->password, $connection->username);

        [$response, $transport, $attempts] = CentralExchange::send(
            fn () => Http::acceptJson()
                ->connectTimeout($timeouts->connect)
                ->timeout($timeouts->request)
                ->post($connection->baseUrl() . self::Path, ['email' => $connection->username, 'password' => $connection->password]),
            repeatable: true,
            attempts: $timeouts->getAttempts,
        );

        if ($response === null || ! $response->successful()) {
            throw CentralExchange::failed($redactor, 'POST', self::Path, $response, $transport, $attempts);
        }

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            throw CentralExchange::unreadable($redactor, 'POST', self::Path, $response, $attempts);
        }

        $this->remember($connection, $token, $response->json('expiresAt'));

        Log::info('Signed in to ODK Central', ['host' => $connection->host()]);

        return $token;
    }

    /** Kept until five minutes before ODK Central ends the session, or twelve hours when it does not say. */
    private function remember(CentralConnection $connection, #[SensitiveParameter] string $token, mixed $expiresAt): void
    {
        $until = now()->toImmutable()->addHours(self::HoursWithoutExpiry);

        try {
            if (is_string($expiresAt) && $expiresAt !== '') {
                $until = CarbonImmutable::parse($expiresAt)->subMinutes(self::MinutesBeforeExpiry);
            }
        } catch (Throwable) {
            // Not a time: the twelve hours stand.
        }

        if ($until->isFuture()) {
            Cache::put($this->cacheKey($connection), Crypt::encryptString($token), $until);
        }
    }
}

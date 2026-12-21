<?php

namespace Stats4sd\OdkLink\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Services\OdkLinkServices\OdkProjectService;

/**
 * The ODK Central session and the project calls that take scalars. C5 rebuilds the rest of the client.
 */
class OdkLinkService
{
    use OdkProjectService;

    private string $tokenCacheKey = 'odk-token';

    public function __construct(protected string $endpoint) {}

    /**
     * Creates a new session + auth token for communication with the ODK Central server
     *
     * @return string $token
     */
    public function authenticate(bool $forceRefresh = false): string
    {
        if ($forceRefresh) {
            $this->forgetToken();
        }

        // if a token exists in the cache, return it. Otherwise, create a new session and store the token.
        return Cache::remember($this->tokenCacheKey, now()->addHours(20), function () {

            Log::info('Creating a new ODK Central session', [
                'endpoint' => $this->endpoint,
                'username' => config('odk-link.odk.username'),
            ]);

            $response = Http::post("{$this->endpoint}/sessions", [
                'email' => config('odk-link.odk.username'),
                'password' => config('odk-link.odk.password'),
            ])
                ->throw()
                ->json();

            return $response['token'];
        });
    }

    /**
     * Drops the cached session token so the next authenticate() call starts a fresh
     * ODK Central session. Needed because the token is cached for 20 hours, but ODK
     * Central can invalidate a session at any point (server restart, session purge,
     * password change) — leaving every request 401ing until the cache expires.
     */
    public function forgetToken(): void
    {
        Cache::forget($this->tokenCacheKey);
    }
}

<?php

namespace Stats4sd\OdkLink\Core\Central;

use SensitiveParameter;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;

/** One ODK Central server and the account the platform uses on it. */
final readonly class CentralConnection
{
    public function __construct(
        public string $url,
        public string $username,
        #[SensitiveParameter]
        public string $password,
    ) {}

    /** Null when ODK_URL, ODK_USERNAME or ODK_PASSWORD is blank. Trims a trailing slash and a trailing /v1. */
    public static function fromConfig(): ?self
    {
        $url = config('odk-link.odk.url');
        $username = config('odk-link.odk.username');
        $password = config('odk-link.odk.password');

        if (! is_string($url) || ! is_string($username) || ! is_string($password)) {
            return null;
        }

        $url = self::withoutApiSuffix($url);

        if ($url === '' || trim($username) === '' || $password === '') {
            return null;
        }

        return new self($url, trim($username), $password);
    }

    /**
     * The configured connection, for anything that is about to send a request. No request is made here.
     *
     * @throws MissingPrecondition with the code and message `odk-link:check` prints
     */
    public static function required(): self
    {
        $connection = self::fromConfig();

        if ($connection !== null) {
            return $connection;
        }

        $url = config('odk-link.odk.url');

        throw MissingPrecondition::because(
            is_string($url) && self::withoutApiSuffix($url) !== ''
                ? HostEnvironment::centralCredentialsMissing()
                : HostEnvironment::centralUrlMissing(),
        );
    }

    public function baseUrl(): string
    {
        return "{$this->url}/v1";
    }

    /** Tells one server and account from another, so nothing cached for one is ever used for the other. */
    public function key(): string
    {
        return hash('sha256', mb_strtolower($this->url) . '|' . mb_strtolower($this->username));
    }

    /** The host name alone, for a log line. */
    public function host(): string
    {
        $host = parse_url($this->url, PHP_URL_HOST);

        return is_string($host) ? $host : 'unknown';
    }

    private static function withoutApiSuffix(string $url): string
    {
        $url = rtrim(trim($url), '/');

        if (str_ends_with(mb_strtolower($url), '/v1')) {
            $url = rtrim(substr($url, 0, -3), '/');
        }

        return $url;
    }
}
